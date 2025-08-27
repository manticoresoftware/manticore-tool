<?php declare(strict_types=1);

namespace Manticore\Service;

use RuntimeException;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Filesystem\Filesystem;

/**
 * Service for managing authentication data for Manticore Search.
 * Handles user and permission operations, file operations, and configuration parsing.
 */
class AuthService
{
	private string $configPath;
	private string $authPath;
	private string $dataDir;
	private string $lockFile;
	private string $authTmpFile;
	private string $httpPort;
	private bool $authEnabled;
	private Filesystem $filesystem;

	/**
	 * Initializes the authentication service with a filesystem instance.
	 */
	public function __construct() {
		$this->filesystem = new Filesystem();
		$this->authEnabled = false;
	}

	/**
	 * Initializes paths for configuration, authentication, and lock files.
	 * @param string $configPath Path to the Manticore Search configuration file (or empty for default)
	 * @param OutputInterface $output Output interface for displaying messages
	 */
	public function initializePaths(string $configPath, OutputInterface $output):void {
		$this->configPath = $configPath ?: $this->findDefaultConfig();
		$output->writeln("Using configuration file: {$this->configPath}");

		$this->httpPort = $this->parseHttpPort($this->configPath);
		$this->authEnabled = $this->checkAuthEnabled($this->configPath);

		$configContent = file_exists($this->configPath) ? (file_get_contents($this->configPath) ?: '') : '';
		if (preg_match('/auth\s*:\s*([^\s]+)/', $configContent, $matches)) {
			$this->authPath = $matches[1] === 'true' || $matches[1] === '1'
				? dirname($this->configPath).'/auth.json' : $matches[1];
		} else {
			$this->authPath = dirname($this->configPath).'/auth.json';
		}
		$this->dataDir = dirname($this->authPath);
		$this->lockFile = $this->dataDir.'/auth.lock';
		$this->authTmpFile = $this->dataDir.'/auth.tmp';

		$output->writeln("Derived auth file path: {$this->authPath}");
	}

	/**
	 * Returns the HTTP port for the Manticore Search instance.
	 * @return string HTTP port (e.g., "127.0.0.1:9308")
	 */
	public function getHttpPort():string {
		return $this->httpPort;
	}

	/**
	 * Checks if authentication is enabled in the configuration.
	 * @return bool True if auth is enabled, false otherwise
	 */
	public function isAuthEnabled():bool {
		return $this->authEnabled;
	}

	/**
	 * Returns the data directory for authentication files.
	 * @return string Data directory path
	 */
	public function getDataDir():string {
		return $this->dataDir;
	}

	/**
	 * Acquires a lock on the authentication data to prevent concurrent modifications.
	 * @param OutputInterface $output Output interface for error messages
	 * @return mixed File handle on success, null on failure
	 */
	public function acquireLock(OutputInterface $output):mixed {
		if (!$this->filesystem->exists($this->dataDir)) {
			$this->filesystem->mkdir($this->dataDir, 0700);
		}

		$lockHandle = @fopen($this->lockFile, 'w');
		if ($lockHandle === false || !flock($lockHandle, LOCK_EX | LOCK_NB)) {
			if ($lockHandle !== false) {
				fclose($lockHandle);
			}
			$output->writeln(
				"ERROR: Unable to acquire lock at '{$this->lockFile}'. ".
				'Another process might be modifying authentication data. Please try again later.'
			);
			return null;
		}
		return $lockHandle;
	}

	/**
	 * Releases the lock on the authentication data.
	 * @param mixed $lockHandle File handle to release
	 */
	public function releaseLock(mixed $lockHandle):void {
		if (!$lockHandle || !is_resource($lockHandle)) {
			return;
		}

		flock($lockHandle, LOCK_UN);
		fclose($lockHandle);
		$this->filesystem->remove($this->lockFile);
	}

	/**
	 * Reads authentication data from auth.json or auth.tmp.
	 * @param OutputInterface $output Output interface for error messages
	 * @param int $timeoutSeconds Timeout for reading auth.tmp in seconds
	 * @return array{users: array<array{username: string, salt: string, hashes: array<mixed>}>,
	 *     permissions: array<array{username: string, action: string, target: string,
	 *     allow: bool, budget?: array<string, int>}>}
	 */
	public function readAuthData(OutputInterface $output, int $timeoutSeconds = 5):array {
		if (file_exists($this->authTmpFile)) {
			return $this->readAuthTmp($output, $timeoutSeconds);
		}

		if (file_exists($this->authPath)) {
			$content = file_get_contents($this->authPath);
			if ($content === false) {
				return ['users' => [], 'permissions' => []];
			}
			$json = json_decode($content, true);
			if (is_array($json)) {
				/** @var array{users: array<array{username: string, salt: string, hashes: array<mixed>}>, permissions: array<array{username: string, action: string, target: string, allow: bool, budget?: array<string, int>}>} $json */
				return $json;
			}
			return ['users' => [], 'permissions' => []];
		}
		return ['users' => [], 'permissions' => []];
	}

	/**
	 * Adds a new user with the specified username and password.
	 * @param string $username Username to add
	 * @param string $password Password for the user
	 * @param OutputInterface $output Output interface for error messages
	 * @return int Command status (0 for success, 1 for failure)
	 */
	public function addUser(
		string $username,
		string $password,
		OutputInterface $output
	):int {
		/** @var array{users: array<array{username: string, salt: string, hashes: array<mixed>}>, permissions: array<array{username: string, action: string, target: string, allow: bool, budget?: array<string, int>}>} $data */
		$data = $this->readAuthData($output);
		foreach ($data['users'] as $user) {
			if ($user['username'] === $username) {
				$output->writeln("ERROR: User '{$username}' already exists.");
				return Command::FAILURE;
			}
		}

		$salt = $this->generateSalt();
		$hashes = $this->hashPassword($password, $salt);
		$data['users'][] = [
			'username' => $username,
			'salt' => $salt,
			'hashes' => $hashes,
		];

		return $this->writeAuthData($data, $output);
	}

	/**
	 * Generates or updates a token for the specified user.
	 * @param string $username Username for token generation
	 * @param OutputInterface $output Output interface for error messages
	 * @return array{status: int, token: string} Status and generated token
	 */
	public function generateUserToken(string $username, OutputInterface $output):array {
		$data = $this->readAuthData($output);
		/** @var array{users: array<array{username: string, salt: string, hashes: array<mixed>}>, permissions: array<array{username: string, action: string, target: string, allow: bool, budget?: array<string, int>}>} $data */
		$userIndex = array_search($username, array_column($data['users'], 'username'), true);
		if ($userIndex === false) {
			$output->writeln("ERROR: User '{$username}' does not exist.");
			return ['status' => Command::FAILURE, 'token' => ''];
		}

		$token = $this->generateToken();
		$data['users'][$userIndex]['hashes']['bearer_sha256'] = hash(
			'sha256',
			$data['users'][$userIndex]['salt'].hash('sha256', $token)
		);

		$status = $this->writeAuthData($data, $output);
		return ['status' => $status, 'token' => $token];
	}

	/**
	 * Updates the password for an existing user.
	 * @param string $username Username to update
	 * @param string $password New password
	 * @param OutputInterface $output Output interface for error messages
	 * @return int Command status (0 for success, 1 for failure)
	 */
	public function updatePassword(
		string $username,
		string $password,
		OutputInterface $output
	):int {
		$data = $this->readAuthData($output);
		/** @var array{users: array<array{username: string, salt: string, hashes: array<mixed>}>, permissions: array<array{username: string, action: string, target: string, allow: bool, budget?: array<string, int>}>} $data */
		$userIndex = array_search($username, array_column($data['users'], 'username'), true);
		if ($userIndex === false) {
			$output->writeln("ERROR: User '{$username}' does not exist.");
			return Command::FAILURE;
		}

		$salt = $data['users'][$userIndex]['salt'];
		$data['users'][$userIndex]['hashes'] = $this->hashPassword($password, $salt);

		return $this->writeAuthData($data, $output);
	}

	/**
	 * Deletes an existing user and their permissions.
	 * @param string $username Username to delete
	 * @param OutputInterface $output Output interface for error messages
	 * @return int Command status (0 for success, 1 for failure)
	 */
	public function deleteUser(string $username, OutputInterface $output):int {
		$data = $this->readAuthData($output);
		/** @var array{users: array<array{username: string, salt: string, hashes: array<mixed>}>, permissions: array<array{username: string, action: string, target: string, allow: bool, budget?: array<string, int>}>} $data */
		$userIndex = array_search($username, array_column($data['users'], 'username'), true);
		if ($userIndex === false) {
			$output->writeln("ERROR: User '{$username}' does not exist.");
			return Command::FAILURE;
		}

		unset($data['users'][$userIndex]);
		$data['users'] = array_values($data['users']);
		$data['permissions'] = array_filter($data['permissions'], fn($perm):bool => $perm['username'] !== $username);
		$data['permissions'] = array_values($data['permissions']);

		return $this->writeAuthData($data, $output);
	}

	/**
	 * Adds a permission for a user.
	 * @param string $username Username for the permission
	 * @param string $action Action (e.g., read, write)
	 * @param string $target Target (e.g., table name, "*")
	 * @param bool $allow Allow or deny permission
	 * @param string|null $budget Optional JSON-encoded budget
	 * @param OutputInterface $output Output interface for error messages
	 * @return int Command status (0 for success, 1 for failure)
	 */
	public function addPermission(
		string $username,
		string $action,
		string $target,
		bool $allow,
		?string $budget,
		OutputInterface $output
	):int {
		$data = $this->readAuthData($output);
		/** @var array{users: array<array{username: string, salt: string, hashes: array<mixed>}>, permissions: array<array{username: string, action: string, target: string, allow: bool, budget?: array<mixed>}>} $data */

		// Check if user exists
		$userIndex = array_search($username, array_column($data['users'], 'username'), true);
		if ($userIndex === false) {
			$output->writeln("ERROR: User '{$username}' does not exist.");
			return Command::FAILURE;
		}

		if ($this->checkPermissionConflict(
			$data['permissions'],
			$username,
			$action,
			$target,
			$allow,
			$output
		)) {
			// Proceed despite conflict, but warning was shown
		}

		$permission = [
			'username' => $username,
			'action' => $action,
			'target' => $target,
			'allow' => $allow,
		];
		if ($budget !== null) {
			$permission['budget'] = json_decode($budget, true) ?: [];
		}

		$data['permissions'][] = $permission;
		return $this->writeAuthData($data, $output);
	}

	/**
	 * Deletes a specific permission for a user.
	 * @param string $username Username for the permission
	 * @param string $action Action (e.g., read, write)
	 * @param string $target Target (e.g., table name, "*")
	 * @param OutputInterface $output Output interface for error messages
	 * @return int Command status (0 for success, 1 for failure)
	 */
	public function deletePermission(
		string $username,
		string $action,
		string $target,
		OutputInterface $output
	):int {
		$data = $this->readAuthData($output);
		/** @var array{users: array<array{username: string, salt: string, hashes: array<mixed>}>, permissions: array<array{username: string, action: string, target: string, allow: bool, budget?: array<string, int>}>} $data */

		// Check if user exists
		$userIndex = array_search($username, array_column($data['users'], 'username'), true);
		if ($userIndex === false) {
			$output->writeln("ERROR: User '{$username}' does not exist.");
			return Command::FAILURE;
		}

		$data['permissions'] = array_filter(
			$data['permissions'], fn($perm):bool =>
			!($perm['username'] === $username &&
			$perm['action'] === $action &&
			$perm['target'] === $target)
		);
		$data['permissions'] = array_values($data['permissions']);

		return $this->writeAuthData($data, $output);
	}

	/**
	 * Finds the default configuration file from predefined locations.
	 * @return string Path to the configuration file
	 * @throws RuntimeException If no configuration file is found
	 */
	private function findDefaultConfig():string {
		$defaultLocations = [
			'/etc/manticoresearch/manticore.conf',
			'/usr/local/etc/manticore.conf',
			'./manticore.conf',
		];
		foreach ($defaultLocations as $path) {
			if (file_exists($path)) {
				return $path;
			}
		}
		throw new RuntimeException('No configuration file found in default locations.');
	}

	/**
	 * Parses the HTTP port from the configuration file.
	 * @param string $configPath Path to the configuration file
	 * @return string HTTP port (e.g., "127.0.0.1:9308")
	 */
	private function parseHttpPort(string $configPath):string {
		if (!file_exists($configPath)) {
			return '127.0.0.1:9308';
		}
		$configContent = file_get_contents($configPath);
		if ($configContent === false) {
			return '127.0.0.1:9308';
		}
		if (preg_match('/listen\s*=\s*(\S+):http/', $configContent, $matches)) {
			return $matches[1];
		}
		return '127.0.0.1:9308';
	}

	/**
	 * Checks if authentication is enabled in the configuration file.
	 * @param string $configPath Path to the configuration file
	 * @return bool True if auth is enabled, false otherwise
	 */
	private function checkAuthEnabled(string $configPath):bool {
		if (!file_exists($configPath)) {
			return false;
		}
		$configContent = file_get_contents($configPath);
		if ($configContent === false) {
			return false;
		}
		if (preg_match('/auth\s*=\s*(true|1)/i', $configContent) === 1) {
			return true;
		}
		return false;
	}

	/**
	 * Reads authentication data from the temporary auth file (RT Mode).
	 * @param OutputInterface $output Output interface for error messages
	 * @param int $timeoutSeconds Timeout in seconds
	 * @return array{users: array<array{username: string, salt: string, hashes: array<mixed>}>,
	 *     permissions: array<array{username: string, action: string,
	 *     target: string, allow: bool, budget?: array<string, int>}>}
	 */
	private function readAuthTmp(OutputInterface $output, int $timeoutSeconds):array {
		$this->filesystem->touch($this->authTmpFile);
		$this->filesystem->chmod($this->authTmpFile, 0600);

		$start = time();
		while (time() - $start < $timeoutSeconds) {
			if (file_exists($this->authTmpFile) && filesize($this->authTmpFile) > 0) {
				$content = file_get_contents($this->authTmpFile);
				if ($content === false) {
					$output->writeln('ERROR: Failed to read auth tmp file');
					$this->filesystem->remove($this->authTmpFile);
					return ['users' => [], 'permissions' => []];
				}
				$json = json_decode($content, true);
				if (is_array($json)) {
					/** @var array{users: array<array{username: string, salt: string, hashes: array<mixed>}>, permissions: array<array{username: string, action: string, target: string, allow: bool, budget?: array<string, int>}>} $json */
					return $json;
				}
				$output->writeln("ERROR: {$content}");
				$this->filesystem->remove($this->authTmpFile);
				return ['users' => [], 'permissions' => []];
			}
			sleep(1);
		}
		$output->writeln("ERROR: Timeout waiting for Manticore Buddy to populate {$this->authTmpFile}");
		$this->filesystem->remove($this->authTmpFile);
		return ['users' => [], 'permissions' => []];
	}

	/**
	 * Writes authentication data to auth.json or auth.tmp.
	 * @param array<mixed> $data Authentication data
	 * @param OutputInterface $output Output interface for messages
	 * @return int Command status (0 for success, 1 for failure)
	 * @throws RuntimeException If Buddy reports an error in RT Mode
	 */
	private function writeAuthData(array $data, OutputInterface $output):int {
		if (file_exists($this->authTmpFile)) {
			return $this->writeAuthTmp($data, $output);
		}

		$jsonData = json_encode($data, JSON_PRETTY_PRINT);
		if ($jsonData === false) {
			$output->writeln('ERROR: Failed to encode auth data');
			return Command::FAILURE;
		}
		$this->filesystem->dumpFile($this->authPath, $jsonData);
		$this->filesystem->chmod($this->authPath, 0600);
		$output->writeln("Successfully wrote to auth file: {$this->authPath}");
		return Command::SUCCESS;
	}

	/**
	 * Writes authentication data to auth.tmp (RT Mode).
	 * @param array<mixed> $data Authentication data
	 * @param OutputInterface $output Output interface for messages
	 * @param int $timeoutSeconds Timeout in seconds
	 * @return int Command status (0 for success, 1 for failure)
	 * @throws RuntimeException If Buddy reports an error
	 */
	private function writeAuthTmp(
		array $data,
		OutputInterface $output,
		int $timeoutSeconds = 5
	):int {
		$jsonData = json_encode($data, JSON_PRETTY_PRINT);
		if ($jsonData === false) {
			$output->writeln('ERROR: Failed to encode auth data');
			return Command::FAILURE;
		}
		$this->filesystem->dumpFile($this->authTmpFile, $jsonData);
		$this->filesystem->chmod($this->authTmpFile, 0600);
		$output->writeln("Successfully wrote to temporary auth file: {$this->authTmpFile}");

		$start = time();
		while (time() - $start < $timeoutSeconds && file_exists($this->authTmpFile)) {
			$content = file_get_contents($this->authTmpFile);
			if ($content === false) {
				$output->writeln('ERROR: Failed to read auth tmp file');
				$this->filesystem->remove($this->authTmpFile);
				throw new RuntimeException('Failed to read auth tmp file');
			}
			if (!json_decode($content, true)) {
				$output->writeln("ERROR: {$content}");
				$this->filesystem->remove($this->authTmpFile);
				throw new RuntimeException("Buddy reported an error: {$content}");
			}
			sleep(1);
		}
		if (file_exists($this->authTmpFile)) {
			$this->filesystem->remove($this->authTmpFile);
			$output->writeln('Buddy successfully processed the update.');
		}
		return Command::SUCCESS;
	}

	/**
	 * Generates a random salt for password hashing.
	 * @return string 40-character hexadecimal salt
	 */
	private function generateSalt():string {
		return bin2hex(random_bytes(20));
	}

	/**
	 * Generates a random token for authentication.
	 * @return string 64-character hexadecimal token
	 */
	private function generateToken():string {
		return bin2hex(random_bytes(32));
	}

	/**
	 * Generates password hashes for a user.
	 * @param string $password User password
	 * @param string $salt Salt for hashing
	 * @return array{password_sha1_no_salt: string, password_sha256: string, bearer_sha256: string} Password hashes
	 */
	private function hashPassword(string $password, string $salt):array {
		$token = $this->generateToken();
		return [
			'password_sha1_no_salt' => sha1($password),
			'password_sha256' => hash('sha256', $salt.$password),
			'bearer_sha256' => hash('sha256', $salt.hash('sha256', $token)),
		];
	}

	/**
	 * Checks for permission conflicts.
	 * @param array<array{username: string, action: string, target: string,
	 *     allow: bool, budget?: array<mixed>}> $permissions Existing permissions
	 * @param string $username Username for the new permission
	 * @param string $action Action for the new permission
	 * @param string $target Target for the new permission
	 * @param bool $allow Allow or deny for the new permission
	 * @param OutputInterface $output Output interface for warnings
	 * @return bool True if a conflict exists, false otherwise
	 */
	private function checkPermissionConflict(
		array $permissions,
		string $username,
		string $action,
		string $target,
		bool $allow,
		OutputInterface $output
	):bool {
		foreach ($permissions as $perm) {
			if ($perm['username'] === $username
				&& $perm['action'] === $action
				&& $perm['target'] === $target
				&& $perm['allow'] !== $allow) {
				$output->writeln(
					'WARNING: This rule conflicts with an existing '.
					($perm['allow'] ? 'allow' : 'deny')." rule for user '{$username}' on '{$target}'."
				);
				return true;
			}
		}
		return false;
	}
}

<?php declare(strict_types=1);

namespace Manticore\Tests\Functional;

use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\Response;
use Manticore\Command\ManticoreCommand;
use Manticore\Service\AuthService;
use Manticore\Service\HttpService;
use Manticore\Tests\Mockers\HttpServiceMocker;
use Manticore\Tests\Mockers\ManticoreCommandTestTrait;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Filesystem\Filesystem;

/**
 * Functional tests for complete command workflows in ManticoreCommand.
 * @covers \Manticore\Command\ManticoreCommand::__construct
 * @covers \Manticore\Command\ManticoreCommand::configure
 * @covers \Manticore\Command\ManticoreCommand::execute
 * @covers \Manticore\Command\ManticoreCommand::showHelp
 * @covers \Manticore\Command\ManticoreCommand::readPassword
 * @covers \Manticore\Command\ManticoreCommand::addUser
 * @covers \Manticore\Command\ManticoreCommand::generateToken
 * @covers \Manticore\Command\ManticoreCommand::updatePassword
 * @covers \Manticore\Command\ManticoreCommand::deleteUser
 * @covers \Manticore\Command\ManticoreCommand::listUsers
 * @covers \Manticore\Command\ManticoreCommand::addPermission
 * @covers \Manticore\Command\ManticoreCommand::deletePermission
 * @covers \Manticore\Command\ManticoreCommand::listPermissions
 * @covers \Manticore\Service\AuthService::__construct
 * @covers \Manticore\Service\AuthService::initializePaths
 * @covers \Manticore\Service\AuthService::getHttpPort
 * @covers \Manticore\Service\AuthService::isAuthEnabled
 * @covers \Manticore\Service\AuthService::acquireLock
 * @covers \Manticore\Service\AuthService::releaseLock
 * @covers \Manticore\Service\AuthService::parseHttpPort
 * @covers \Manticore\Service\AuthService::checkAuthEnabled
 * @covers \Manticore\Service\AuthService::readAuthData
 * @covers \Manticore\Service\AuthService::writeAuthData
 * @covers \Manticore\Service\AuthService::readAuthTmp
 * @covers \Manticore\Service\AuthService::writeAuthTmp
 * @covers \Manticore\Service\AuthService::addUser
 * @covers \Manticore\Service\AuthService::generateUserToken
 * @covers \Manticore\Service\AuthService::updatePassword
 * @covers \Manticore\Service\AuthService::deleteUser
 * @covers \Manticore\Service\AuthService::addPermission
 * @covers \Manticore\Service\AuthService::deletePermission
 * @covers \Manticore\Service\AuthService::generateSalt
 * @covers \Manticore\Service\AuthService::generateToken
 * @covers \Manticore\Service\AuthService::hashPassword
 * @covers \Manticore\Service\AuthService::checkPermissionConflict
 * @covers \Manticore\Service\HttpService::__construct
 * @covers \Manticore\Service\HttpService::isManticoreRunning
 */
final class ManticoreCommandFunctionalTest extends TestCase
{
	use ManticoreCommandTestTrait;

	private const TEST_USERNAME = 'testuser';
	private const TEST_PASSWORD = 'secret_password';
	private const NEW_PASSWORD = 'new_password';
	private const TEST_ACTION = 'read';
	private const TEST_TARGET = '*';
	private const EXPECTED_SUCCESS_MESSAGE = 'Successfully wrote to auth file';
	private const EXPECTED_TMP_SUCCESS_MESSAGE = 'Successfully wrote to temporary auth file';
	private const EXPECTED_BUDDY_MESSAGE = 'Buddy successfully processed the update';

	private string $tempDir;
	private string $configPath;
	private string $authPath;
	private string $authTmpFile;
	private Filesystem $filesystem;

	/**
	 * Helper method to add a test user with default credentials.
	 */
	private function addTestUser(string $username = self::TEST_USERNAME, string $password = self::TEST_PASSWORD): void {
		$this->commandTester->setInputs([$password]);
		$this->commandTester->execute(
			[
			'operation' => 'user add',
			'arguments' => [$username],
			'--config' => $this->configPath,
			]
		);
	}

	/**
	 * Helper method to add a test permission.
	 */
	private function addTestPermission(
		string $username = self::TEST_USERNAME,
		string $action = self::TEST_ACTION,
		string $target = self::TEST_TARGET,
		bool $allow = true
	): void {
		$this->commandTester->execute(
			[
			'operation' => 'permission add',
			'--config' => $this->configPath,
			'arguments' => [
				'--user', $username,
				'--action', $action,
				'--target', $target,
				'--allow', $allow ? 'true' : 'false',
			],
			]
		);
	}

	/**
	 * Helper method to get auth data from file.
	 */
	/**
	 * @return array<mixed>
	 */
	private function getAuthData(): array {
		$content = file_get_contents($this->authPath);
		if ($content === false) {
			throw new \RuntimeException('Failed to read auth file');
		}
		$data = json_decode($content, true);
		if (!is_array($data)) {
			throw new \RuntimeException('Invalid JSON in auth file');
		}
		return $data;
	}

	/**
	 * Helper method to assert command success.
	 */
	private function assertCommandSuccess(?string $expectedOutput = null): void {
		$output = $this->commandTester->getDisplay();
		if ($expectedOutput) {
			$this->assertStringContainsString($expectedOutput, $output);
		}
		$this->assertSame(0, $this->commandTester->getStatusCode());
	}

	/**
	 * Helper method to assert auth file contains specific user.
	 */
	private function assertAuthFileContainsUser(string $username): void {
		$authData = $this->getAuthData();
		/** @var array{users: array<array<mixed>>, permissions: array<array<mixed>>} $authData */
		$this->assertCount(1, $authData['users']);
		$this->assertSame($username, $authData['users'][0]['username']);
	}

	/**
	 * Data provider for permission test cases.
	 * @return array<array<mixed>>
	 */
	public function permissionDataProvider(): array {
		return [
			'read_all' => ['read', '*', true],
			'write_specific' => ['write', 'table/test', false],
			'schema_wildcard' => ['schema', 'table/*', true],
			'admin_all' => ['admin', '*', true],
		];
	}

	protected function setUp(): void {
		$this->tempDir = sys_get_temp_dir() . '/manticore_test_' . uniqid();
		$this->configPath = $this->tempDir . '/manticore.conf';
		$this->authPath = $this->tempDir . '/auth.json';
		$this->authTmpFile = $this->tempDir . '/auth.tmp';
		$this->filesystem = new Filesystem();
		$this->filesystem->mkdir($this->tempDir);

		$this->setupConfigAndAuthFiles();
		$this->setupManticoreCommandWithHttpService($this->createHttpServiceForFunctionalTests());
	}

	/**
	 * Setup config and auth files for testing.
	 */
	private function setupConfigAndAuthFiles(): void {
		$this->filesystem->dumpFile(
			$this->configPath,
			<<<EOT
searchd {
    listen = 127.0.0.1:9308:http
    auth = true
}
EOT
		);

		$jsonData = json_encode(['users' => [], 'permissions' => []]);
		if ($jsonData === false) {
			throw new \RuntimeException('Failed to encode auth data');
		}
		$this->filesystem->dumpFile(
			$this->authPath,
			$jsonData
		);
		$this->filesystem->chmod($this->authPath, 0600);
	}

	/**
	 * Create HTTP service with multiple mock responses for functional tests.
	 */
	private function createHttpServiceForFunctionalTests(int $responseCount = 10): HttpService {
		$mockResponse = new Response(
			200,
			['Content-Type' => 'application/json'],
			'{"error":"Authorization header field missed"}'
		);
		$responses = array_fill(0, $responseCount, $mockResponse);

		$mock = new MockHandler($responses);
		$handlerStack = HandlerStack::create($mock);
		$client = new \GuzzleHttp\Client(['handler' => $handlerStack]);

		return new HttpService($client);
	}

	protected function tearDown(): void {
		$this->filesystem->remove($this->tempDir);
	}

	public function testAddUserInteractive(): void {
		$this->addTestUser();

		$this->assertCommandSuccess(self::EXPECTED_SUCCESS_MESSAGE);
		$this->assertAuthFileContainsUser(self::TEST_USERNAME);
		$this->assertSame(0600, fileperms($this->authPath) & 0777, 'auth.json should have 0600 permissions');
	}

	public function testGenerateToken(): void {
		$this->addTestUser();

		$this->commandTester->execute(
			[
			'operation' => 'user token',
			'arguments' => [self::TEST_USERNAME],
			'--config' => $this->configPath,
			]
		);

		$this->assertCommandSuccess();
		$this->assertStringContainsString(
			'Generated token for \'' . self::TEST_USERNAME . '\':',
			$this->commandTester->getDisplay()
		);
		$this->assertAuthFileContainsUser(self::TEST_USERNAME);
	}

	public function testUpdatePassword(): void {
		$this->addTestUser();

		$this->commandTester->setInputs([self::NEW_PASSWORD]);
		$this->commandTester->execute(
			[
			'operation' => 'user password',
			'arguments' => [self::TEST_USERNAME],
			'--config' => $this->configPath,
			]
		);

		$this->assertCommandSuccess(self::EXPECTED_SUCCESS_MESSAGE);
		$this->assertAuthFileContainsUser(self::TEST_USERNAME);
	}

	public function testDeleteUser(): void {
		$this->addTestUser();

		$this->commandTester->execute(
			[
			'operation' => 'user delete',
			'arguments' => [self::TEST_USERNAME],
			'--config' => $this->configPath,
			]
		);

		$this->assertCommandSuccess(self::EXPECTED_SUCCESS_MESSAGE);

		$authData = $this->getAuthData();
		$this->assertEmpty($authData['users']);
	}

	public function testListUsers(): void {
		$this->addTestUser();

		$this->commandTester->execute(
			[
			'operation' => 'user list',
			'--config' => $this->configPath,
			]
		);

		$this->assertCommandSuccess();
		$this->assertStringContainsString('| ' . self::TEST_USERNAME . '    |', $this->commandTester->getDisplay());
	}

	public function testAddPermission(): void {
		$this->addTestUser();
		$this->addTestPermission();

		$this->assertCommandSuccess(self::EXPECTED_SUCCESS_MESSAGE);

		$authData = $this->getAuthData();
		/** @var array{users: array<array<mixed>>, permissions: array<array<mixed>>} $authData */
		$this->assertCount(1, $authData['permissions']);
		$this->assertSame(self::TEST_USERNAME, $authData['permissions'][0]['username']);
		$this->assertSame(self::TEST_ACTION, $authData['permissions'][0]['action']);
		$this->assertSame(self::TEST_TARGET, $authData['permissions'][0]['target']);
		$this->assertTrue($authData['permissions'][0]['allow']);
	}

	public function testDeletePermission(): void {
		$this->addTestUser();
		$this->addTestPermission();

		$this->commandTester->execute(
			[
			'operation' => 'permission delete',
			'--config' => $this->configPath,
			'arguments' => [
				'--user', self::TEST_USERNAME,
				'--action', self::TEST_ACTION,
				'--target', self::TEST_TARGET,
			],
			]
		);

		$this->assertCommandSuccess(self::EXPECTED_SUCCESS_MESSAGE);

		$authData = $this->getAuthData();
		$this->assertEmpty($authData['permissions']);
	}

	public function testListPermissions(): void {
		$this->addTestUser();
		$this->addTestPermission();

		$this->commandTester->execute(
			[
			'operation' => 'permission list',
			'--config' => $this->configPath,
			]
		);

		$this->assertCommandSuccess();
		$expectedOutput = '| ' . self::TEST_USERNAME . '    | ' .
			self::TEST_ACTION . '   | ' .
			self::TEST_TARGET . '             | true  | null                     |';
		$this->assertStringContainsString($expectedOutput, $this->commandTester->getDisplay());
	}

	/**
	 * Test adding user with empty password (should fail).
	 */
	public function testAddUserWithEmptyPassword(): void {
		$this->commandTester->setInputs(['']);
		$this->commandTester->execute(
			[
			'operation' => 'user add',
			'arguments' => [self::TEST_USERNAME],
			'--config' => $this->configPath,
			]
		);

		$this->assertSame(1, $this->commandTester->getStatusCode());
		$this->assertStringContainsString('ERROR: Password cannot be empty', $this->commandTester->getDisplay());
	}

	/**
	 * Test adding user with existing username (should fail).
	 */
	public function testAddUserWithExistingUsername(): void {
		$this->addTestUser();

		$this->commandTester->setInputs([self::TEST_PASSWORD]);
		$this->commandTester->execute(
			[
			'operation' => 'user add',
			'arguments' => [self::TEST_USERNAME],
			'--config' => $this->configPath,
			]
		);

		$this->assertSame(1, $this->commandTester->getStatusCode());
		$this->assertStringContainsString(
			'ERROR: User \'' . self::TEST_USERNAME . '\' already exists',
			$this->commandTester->getDisplay()
		);
	}

	/**
	 * Test deleting non-existent user (should fail).
	 */
	public function testDeleteNonexistentUser(): void {
		$this->commandTester->execute(
			[
			'operation' => 'user delete',
			'arguments' => ['nonexistent'],
			'--config' => $this->configPath,
			]
		);

		$this->assertSame(1, $this->commandTester->getStatusCode());
		$this->assertStringContainsString(
			'ERROR: User \'nonexistent\' does not exist',
			$this->commandTester->getDisplay()
		);
	}

	/**
	 * Test adding permission for non-existent user (should fail).
	 */
	public function testAddPermissionForNonexistentUser(): void {
		$this->commandTester->execute(
			[
			'operation' => 'permission add',
			'--config' => $this->configPath,
			'arguments' => [
				'--user', 'nonexistent',
				'--action', self::TEST_ACTION,
				'--target', self::TEST_TARGET,
				'--allow', 'true',
			],
			]
		);

		$this->assertSame(1, $this->commandTester->getStatusCode());
		$this->assertStringContainsString(
			'ERROR: User \'nonexistent\' does not exist',
			$this->commandTester->getDisplay()
		);
	}

	/**
	 * Test various permission combinations using data provider.
	 *
	 * @dataProvider permissionDataProvider
	 */
	public function testAddPermissionCombinations(string $action, string $target, bool $allow): void {
		$this->addTestUser();
		$this->addTestPermission(self::TEST_USERNAME, $action, $target, $allow);

		$this->assertCommandSuccess(self::EXPECTED_SUCCESS_MESSAGE);

		$authData = $this->getAuthData();
		/** @var array{users: array<array<mixed>>, permissions: array<array<mixed>>} $authData */
		$this->assertCount(1, $authData['permissions']);
		$permission = $authData['permissions'][0];
		$this->assertSame(self::TEST_USERNAME, $permission['username']);
		$this->assertSame($action, $permission['action']);
		$this->assertSame($target, $permission['target']);
		$this->assertSame($allow, $permission['allow']);
	}

	/**
	 * Test adding user with special characters in username.
	 */
	public function testAddUserWithSpecialCharacters(): void {
		$specialUsername = 'test_user@domain.com';

		$this->commandTester->setInputs([self::TEST_PASSWORD]);
		$this->commandTester->execute(
			[
			'operation' => 'user add',
			'arguments' => [$specialUsername],
			'--config' => $this->configPath,
			]
		);

		$this->assertCommandSuccess(self::EXPECTED_SUCCESS_MESSAGE);
		$this->assertAuthFileContainsUser($specialUsername);
	}

	/**
	 * Test generating token for non-existent user (should fail).
	 */
	public function testGenerateTokenForNonexistentUser(): void {
		$this->commandTester->execute(
			[
			'operation' => 'user token',
			'arguments' => ['nonexistent'],
			'--config' => $this->configPath,
			]
		);

		$this->assertSame(1, $this->commandTester->getStatusCode());
		$this->assertStringContainsString(
			'ERROR: User \'nonexistent\' does not exist',
			$this->commandTester->getDisplay()
		);
	}

	/**
	 * Test updating password for non-existent user (should fail).
	 */
	public function testUpdatePasswordForNonexistentUser(): void {
		$this->commandTester->setInputs([self::NEW_PASSWORD]);
		$this->commandTester->execute(
			[
			'operation' => 'user password',
			'arguments' => ['nonexistent'],
			'--config' => $this->configPath,
			]
		);

		$this->assertSame(1, $this->commandTester->getStatusCode());
		$this->assertStringContainsString(
			'ERROR: User \'nonexistent\' does not exist',
			$this->commandTester->getDisplay()
		);
	}

	/**
	 * Test deleting permission for non-existent user (should fail).
	 */
	public function testDeletePermissionForNonexistentUser(): void {
		$this->commandTester->execute(
			[
			'operation' => 'permission delete',
			'--config' => $this->configPath,
			'arguments' => [
				'--user', 'nonexistent',
				'--action', self::TEST_ACTION,
				'--target', self::TEST_TARGET,
			],
			]
		);

		$this->assertSame(1, $this->commandTester->getStatusCode());
		$this->assertStringContainsString(
			'ERROR: User \'nonexistent\' does not exist',
			$this->commandTester->getDisplay()
		);
	}

	/**
	 * Test permission conflict detection.
	 */
	public function testPermissionConflict(): void {
		$this->addTestUser();

		// Add first permission
		$this->addTestPermission(self::TEST_USERNAME, 'read', '*', true);

		// Add conflicting permission (same user/action/target but different allow)
		$this->commandTester->execute(
			[
			'operation' => 'permission add',
			'--config' => $this->configPath,
			'arguments' => [
				'--user', self::TEST_USERNAME,
				'--action', 'read',
				'--target', '*',
				'--allow', 'false',
			],
			]
		);

		$this->assertCommandSuccess(self::EXPECTED_SUCCESS_MESSAGE);
		$this->assertStringContainsString(
			'WARNING: This rule conflicts with an existing',
			$this->commandTester->getDisplay()
		);
	}

	/**
	 * Test help command execution.
	 */
	public function testHelpCommand(): void {
		$this->commandTester->execute(
			[
			'operation' => '--help',
			'--config' => $this->configPath,
			]
		);

		$this->assertCommandSuccess();
		$this->assertStringContainsString('Manticore Search Management Tool', $this->commandTester->getDisplay());
		$this->assertStringContainsString('Usage:', $this->commandTester->getDisplay());
	}

	/**
	 * Test help command with -h flag.
	 */
	public function testHelpCommandShort(): void {
		$this->commandTester->execute(
			[
			'operation' => '-h',
			'--config' => $this->configPath,
			]
		);

		$this->assertCommandSuccess();
		$this->assertStringContainsString('Manticore Search Management Tool', $this->commandTester->getDisplay());
	}

	/**
	 * Test empty command (should show help).
	 */
	public function testEmptyCommand(): void {
		$this->commandTester->execute(
			[
			'operation' => '',
			'--config' => $this->configPath,
			]
		);

		$this->assertCommandSuccess();
		$this->assertStringContainsString(
			'Manticore Search Management Tool',
			$this->commandTester->getDisplay()
		);
	}

	/**
	 * Test invalid command execution.
	 */
	public function testInvalidCommand(): void {
		$this->commandTester->execute(
			[
			'operation' => 'invalid command',
			'--config' => $this->configPath,
			]
		);

		$this->assertSame(1, $this->commandTester->getStatusCode());
		$this->assertStringContainsString(
			"ERROR: Unknown command 'invalid command'",
			$this->commandTester->getDisplay()
		);
	}

	/**
	 * Test addUser with missing username.
	 */
	public function testAddUserMissingUsername(): void {
		$this->commandTester->execute(
			[
			'operation' => 'user add',
			'arguments' => [],
			'--config' => $this->configPath,
			]
		);

		$this->assertSame(1, $this->commandTester->getStatusCode());
		$this->assertStringContainsString('ERROR: Username is required.', $this->commandTester->getDisplay());
	}

	/**
	 * Test generateToken with missing username.
	 */
	public function testGenerateTokenMissingUsername(): void {
		$this->commandTester->execute(
			[
			'operation' => 'user token',
			'arguments' => [],
			'--config' => $this->configPath,
			]
		);

		$this->assertSame(1, $this->commandTester->getStatusCode());
		$this->assertStringContainsString('ERROR: Username is required.', $this->commandTester->getDisplay());
	}

	/**
	 * Test updatePassword with missing username.
	 */
	public function testUpdatePasswordMissingUsername(): void {
		$this->commandTester->setInputs([self::NEW_PASSWORD]);
		$this->commandTester->execute(
			[
			'operation' => 'user password',
			'arguments' => [],
			'--config' => $this->configPath,
			]
		);

		$this->assertSame(1, $this->commandTester->getStatusCode());
		$this->assertStringContainsString('ERROR: Username is required.', $this->commandTester->getDisplay());
	}

	/**
	 * Test deleteUser with missing username.
	 */
	public function testDeleteUserMissingUsername(): void {
		$this->commandTester->execute(
			[
			'operation' => 'user delete',
			'arguments' => [],
			'--config' => $this->configPath,
			]
		);

		$this->assertSame(1, $this->commandTester->getStatusCode());
		$this->assertStringContainsString('ERROR: Username is required.', $this->commandTester->getDisplay());
	}

	/**
	 * Test addPermission with missing required arguments.
	 */
	public function testAddPermissionMissingArguments(): void {
		$this->commandTester->execute(
			[
			'operation' => 'permission add',
			'arguments' => ['--user', self::TEST_USERNAME],
			'--config' => $this->configPath,
			]
		);

		$this->assertSame(1, $this->commandTester->getStatusCode());
		$this->assertStringContainsString(
			'ERROR: Missing required arguments: --user, --action, --target, --allow',
			$this->commandTester->getDisplay()
		);
	}

	/**
	 * Test addPermission with invalid allow value.
	 */
	public function testAddPermissionInvalidAllowValue(): void {
		$this->commandTester->execute(
			[
			'operation' => 'permission add',
			'arguments' => [
				'--user', self::TEST_USERNAME,
				'--action', self::TEST_ACTION,
				'--target', self::TEST_TARGET,
				'--allow', 'invalid',
			],
			'--config' => $this->configPath,
			]
		);

		$this->assertSame(1, $this->commandTester->getStatusCode());
		$this->assertStringContainsString('ERROR: --allow must be true or false.', $this->commandTester->getDisplay());
	}

	/**
	 * Test deletePermission with missing required arguments.
	 */
	public function testDeletePermissionMissingArguments(): void {
		$this->commandTester->execute(
			[
			'operation' => 'permission delete',
			'arguments' => ['--user', self::TEST_USERNAME],
			'--config' => $this->configPath,
			]
		);

		$this->assertSame(1, $this->commandTester->getStatusCode());
		$this->assertStringContainsString(
			'ERROR: Missing required arguments: --user, --action, --target',
			$this->commandTester->getDisplay()
		);
	}

	/**
	 * Test Manticore not running scenario.
	 */
	public function testManticoreNotRunning(): void {
		// Create a mock that always returns false for isManticoreRunning
		$authService = $this->createMock(AuthService::class);
		$authService->method('initializePaths');
		$authService->method('getHttpPort')->willReturn('127.0.0.1:9308');
		$authService->method('isAuthEnabled')->willReturn(true);

		$httpService = $this->createMock(HttpService::class);
		$httpService->method('isManticoreRunning')->willReturn(false);

		$command = new ManticoreCommand($httpService, $authService);
		$this->application->add($command);
		$this->commandTester = new CommandTester($this->application->find('manticore'));

		$this->commandTester->execute(
			[
			'operation' => 'user list',
			'--config' => $this->configPath,
			]
		);

		$this->assertSame(1, $this->commandTester->getStatusCode());
		$this->assertStringContainsString(
			'ERROR: The Manticore Search instance is not running',
			$this->commandTester->getDisplay()
		);
	}

	/**
	 * Test lock acquisition failure.
	 */
	public function testLockAcquisitionFailure(): void {
		$authService = $this->createMock(AuthService::class);
		$authService->method('initializePaths');
		$authService->method('getHttpPort')->willReturn('127.0.0.1:9308');
		$authService->method('isAuthEnabled')->willReturn(true);
		$authService->method('acquireLock')->willReturnCallback(
			function ($output) {
				$output->writeln(
					"ERROR: Unable to acquire lock at '/tmp/auth.lock'. ".
					'Another process might be modifying authentication data. Please try again later.'
				);
				return false;
			}
		);

		$httpService = HttpServiceMocker::create();
		$command = new ManticoreCommand($httpService, $authService);
		$this->application->add($command);
		$this->commandTester = new CommandTester($this->application->find('manticore'));

		$this->commandTester->execute(
			[
			'operation' => 'user list',
			'--config' => $this->configPath,
			]
		);

		$this->assertSame(1, $this->commandTester->getStatusCode());
		$this->assertStringContainsString('ERROR: Unable to acquire lock', $this->commandTester->getDisplay());
	}

	/**
	 * Test authentication disabled notice.
	 */
	public function testAuthDisabledNotice(): void {
		$authService = $this->createMock(AuthService::class);
		$authService->method('initializePaths');
		$authService->method('getHttpPort')->willReturn('127.0.0.1:9308');
		$authService->method('isAuthEnabled')->willReturn(false);
		$authService->method('acquireLock')->willReturn(true);
		$authService->method('releaseLock');
		$authService->method('readAuthData')->willReturn(['users' => [], 'permissions' => []]);

		$httpService = HttpServiceMocker::create();
		$command = new ManticoreCommand($httpService, $authService);
		$this->application->add($command);
		$this->commandTester = new CommandTester($this->application->find('manticore'));

		$this->commandTester->execute(
			[
			'operation' => 'user list',
			'--config' => $this->configPath,
			]
		);

		$this->assertCommandSuccess();
		$this->assertStringContainsString('NOTICE: Authentication is not enabled', $this->commandTester->getDisplay());
	}

	/**
	 * Test readPassword method with interactive input.
	 */
	public function testReadPasswordInteractive(): void {
		$command = new ManticoreCommand(HttpServiceMocker::create(), new AuthService());
		$this->application->add($command);
		$this->commandTester = new CommandTester($this->application->find('manticore'));

		// Test with interactive input that provides a password
		$this->commandTester->setInputs(['testpassword']);
		$this->commandTester->execute(
			[
			'operation' => 'user add',
			'arguments' => ['testuser'],
			'--config' => $this->configPath,
			]
		);

		$this->assertCommandSuccess(self::EXPECTED_SUCCESS_MESSAGE);
	}

	/**
	 * Test readPassword method with non-interactive input (STDIN).
	 */
	public function testReadPasswordNonInteractive(): void {
		$command = new ManticoreCommand(HttpServiceMocker::create(), new AuthService());
		$this->application->add($command);
		$this->commandTester = new CommandTester($this->application->find('manticore'));

		// Test with non-interactive input (empty password should fail)
		$this->commandTester->setInputs(['']);
		$this->commandTester->execute(
			[
			'operation' => 'user add',
			'arguments' => ['testuser'],
			'--config' => $this->configPath,
			]
		);

		$this->assertSame(1, $this->commandTester->getStatusCode());
		$this->assertStringContainsString('ERROR: Password cannot be empty', $this->commandTester->getDisplay());
	}

	public function testListUsersRTMode(): void {
		$this->setupRTModeAuthTmpFile();

		$this->commandTester->execute(
			[
			'operation' => 'user list',
			'--config' => $this->configPath,
			]
		);

		$this->assertCommandSuccess();
		$this->assertStringContainsString('| ' . self::TEST_USERNAME . '    |', $this->commandTester->getDisplay());
		$this->assertSame(0600, fileperms($this->authTmpFile) & 0777, 'auth.tmp should have 0600 permissions');
	}

	public function testAddPermissionRTMode(): void {
		$this->setupRTModeAuthTmpFile();

		$this->commandTester->execute(
			[
			'operation' => 'permission add',
			'--config' => $this->configPath,
			'arguments' => [
				'--user', self::TEST_USERNAME,
				'--action', self::TEST_ACTION,
				'--target', self::TEST_TARGET,
				'--allow', 'true',
			],
			]
		);

		$this->assertCommandSuccess();
		$this->assertStringContainsString(self::EXPECTED_TMP_SUCCESS_MESSAGE, $this->commandTester->getDisplay());
		$this->assertStringContainsString(self::EXPECTED_BUDDY_MESSAGE, $this->commandTester->getDisplay());
		// auth.tmp is removed after successful processing in RT mode
		$this->assertFileDoesNotExist($this->authTmpFile);
	}

	/**
	 * Setup auth.tmp file with test user data for RT mode testing.
	 */
	private function setupRTModeAuthTmpFile(): void {
		$jsonData = json_encode(
			[
			'users' => [
				[
					'username' => self::TEST_USERNAME,
					'salt' => '123',
					'hashes' => ['password_sha1_no_salt' => '*'],
				],
			],
			'permissions' => [],
			]
		);
		if ($jsonData === false) {
			throw new \RuntimeException('Failed to encode auth tmp data');
		}
		$this->filesystem->dumpFile(
			$this->authTmpFile,
			$jsonData
		);
		$this->filesystem->chmod($this->authTmpFile, 0600);
	}
}

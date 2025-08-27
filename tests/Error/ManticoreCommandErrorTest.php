<?php declare(strict_types=1);

namespace Manticore\Tests\Error;

use Manticore\Service\AuthService;
use Manticore\Tests\Mockers\AuthServiceMocker;
use Manticore\Tests\Mockers\HttpServiceMocker;
use Manticore\Tests\Mockers\ManticoreCommandTestTrait;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;

/**
 * Error condition tests for ManticoreCommand.
 * @covers \Manticore\Command\ManticoreCommand::__construct
 * @covers \Manticore\Command\ManticoreCommand::configure
 * @covers \Manticore\Command\ManticoreCommand::execute
 * @covers \Manticore\Command\ManticoreCommand::showHelp
 * @covers \Manticore\Command\ManticoreCommand::readPassword
 * @covers \Manticore\Command\ManticoreCommand::addUser
 * @covers \Manticore\Command\ManticoreCommand::updatePassword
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
final class ManticoreCommandErrorTest extends TestCase
{
	use ManticoreCommandTestTrait;

	private string $tempDir;
	private AuthServiceMocker $authMocker;
	private Filesystem $filesystem;

	protected function setUp(): void {
		$this->tempDir = sys_get_temp_dir() . '/manticore_test_' . uniqid();
		$this->authMocker = new AuthServiceMocker();
		$this->filesystem = new Filesystem();
		$this->filesystem->mkdir($this->tempDir);

		$this->setupManticoreCommand();
	}

	/**
	 * Tests adding a user with a missing username.
	 */
	public function testAddUserMissingUsername(): void {
		$this->commandTester->execute(
			[
			'operation' => 'user add',
			'--config' => $this->tempDir . '/manticore.conf',
			]
		);

		$output = $this->commandTester->getDisplay();
		$this->assertStringContainsString('ERROR: Username is required', $output);
		$this->assertEquals(1, $this->commandTester->getStatusCode());
	}

	/**
	 * Tests adding a user with valid input (password handled by PHPUNIT_TEST).
	 */
	public function testAddUserSuccess(): void {
		$username = 'testuser';
		$this->commandTester->setInputs(['secret_password']);

		$this->commandTester->execute(
			[
			'operation' => 'user add',
			'arguments' => [$username],
			'--config' => $this->tempDir . '/manticore.conf',
			]
		);

		$output = $this->commandTester->getDisplay();
		$this->assertStringContainsString("Added user '{$username}'", $output);
		$this->assertEquals(0, $this->commandTester->getStatusCode());
	}

	/**
	 * Tests adding a user with an empty password.
	 */
	public function testAddUserEmptyPassword(): void {
		$username = 'testuser';
		$this->commandTester->setInputs(['']);
		$this->commandTester->execute(
			[
			'operation' => 'user add',
			'arguments' => [$username],
			'--config' => $this->tempDir . '/manticore.conf',
			]
		);
		$output = $this->commandTester->getDisplay();
		$this->assertStringContainsString('ERROR: Password cannot be empty', $output);
		$this->assertEquals(1, $this->commandTester->getStatusCode());
	}

	/**
	 * Tests adding a duplicate user.
	 */
	public function testAddUserDuplicate(): void {
		// Create temporary auth setup
		['authPath' => $authPath, 'configPath' => $configPath] = $this->createTempAuthSetup($this->tempDir);

		$this->setupManticoreCommandWithServices(HttpServiceMocker::create(), new AuthService());

		// First add user - should succeed
		$this->commandTester->setInputs(['secret_password']);
		$result1 = $this->commandTester->execute(
			[
			'operation' => 'user add',
			'arguments' => ['testuser'],
			'--config' => $configPath,
			]
		);
		$this->assertEquals(0, $result1);

		// Second add user with same name - should fail
		$this->commandTester->setInputs(['secret_password']);
		$result2 = $this->commandTester->execute(
			[
			'operation' => 'user add',
			'arguments' => ['testuser'],
			'--config' => $configPath,
			]
		);
		$output = $this->commandTester->getDisplay();
		$this->assertStringContainsString("ERROR: User 'testuser' already exists", $output);
		$this->assertStringNotContainsString('NOTICE: Authentication is not enabled', $output);
		$this->assertEquals(1, $result2);

		// Verify only one user exists in the file
		$content = file_get_contents($authPath);
		if ($content === false) {
			$this->fail('Failed to read auth file');
		}
		$authData = json_decode($content, true);
		if (!is_array($authData)) {
			$this->fail('Invalid JSON in auth file');
		}
		/** @var array{users: array<array<mixed>>, permissions: array<mixed>} $authData */
		$this->assertCount(1, $authData['users']);
		$this->assertSame('testuser', $authData['users'][0]['username']);
	}

	/**
	 * Tests generating a token for a non-existing user.
	 */
	public function testGenerateTokenNonExistingUser(): void {
		 $userName = 'testuser222';

		 // Create a mock that fails for non-existing user
		$authService = $this->authMocker->createWithErrors(
			[
			 'generateUserToken' => function ($username, $output) {
				if ($username === 'testuser222') {
					$output->writeln("ERROR: User '{$username}' does not exist.");
					return ['status' => 1, 'token' => ''];
				}
				 return ['status' => 0, 'token' => 'test_token'];
			 },
			 ]
		);

		 $this->setupManticoreCommandWithServices(HttpServiceMocker::create(), $authService);

		$this->commandTester->execute(
			[
			'operation' => 'user token',
			'arguments' => [$userName],
			'--config' => $this->tempDir . '/manticore.conf',
			]
		);
		$output = $this->commandTester->getDisplay();
		$this->assertStringContainsString("ERROR: User '$userName' does not exist", $output);
		$this->assertStringNotContainsString('NOTICE: Authentication is not enabled', $output);
		$this->assertEquals(1, $this->commandTester->getStatusCode());
	}

	/**
	 * Tests updating the password for a non-existing user.
	 */
	public function testUpdatePasswordNonExistingUser(): void {
		$userName = 'testuser';

		// Create a mock that fails for non-existing user
		$authService = $this->authMocker->createWithErrors(
			[
			'updatePassword' => function ($username, $password, $output) {
				unset($password);
				if ($username === 'testuser') {
					$output->writeln("ERROR: User '{$username}' does not exist.");
					return 1;
				}
				return 0;
			},
			]
		);

		$this->setupManticoreCommandWithServices(HttpServiceMocker::create(), $authService);

		$this->commandTester->setInputs(['secret_password']);
		$this->commandTester->execute(
			[
			'operation' => 'user password',
			'arguments' => [$userName],
			'--config' => $this->tempDir . '/manticore.conf',
			]
		);
		$output = $this->commandTester->getDisplay();
		$this->assertStringContainsString("ERROR: User '$userName' does not exist", $output);
		$this->assertStringNotContainsString('NOTICE: Authentication is not enabled', $output);
		$this->assertEquals(1, $this->commandTester->getStatusCode());
	}

	/**
	 * Tests updating password with empty password.
	 */
	public function testUpdatePasswordWithEmptyPassword(): void {
		$userName = 'testuser';

		// First add a user
		$this->commandTester->setInputs(['secret_password']);
		$this->commandTester->execute(
			[
			'operation' => 'user add',
			'arguments' => [$userName],
			'--config' => $this->tempDir . '/manticore.conf',
			]
		);

		// Try to update password with empty password
		$this->commandTester->setInputs(['']);
		$this->commandTester->execute(
			[
			'operation' => 'user password',
			'arguments' => [$userName],
			'--config' => $this->tempDir . '/manticore.conf',
			]
		);

		$this->assertSame(1, $this->commandTester->getStatusCode());
		$this->assertStringContainsString('ERROR: Password cannot be empty', $this->commandTester->getDisplay());
		$this->assertStringNotContainsString(
			'NOTICE: Authentication is not enabled',
			$this->commandTester->getDisplay()
		);
	}

	/**
	 * Tests deleting a non-existing user.
	 */
	public function testDeleteNonExistingUser(): void {
		$userName = 'testuser';

		// Create a mock that fails for non-existing user
		$authService = $this->authMocker->createWithErrors(
			[
			'deleteUser' => function ($username, $output) {
				if ($username === 'testuser') {
					$output->writeln("ERROR: User '{$username}' does not exist.");
					return 1;
				}
				return 0;
			},
			]
		);

		$this->setupManticoreCommandWithServices(HttpServiceMocker::create(), $authService);

		$this->commandTester->execute(
			[
			'operation' => 'user delete',
			'arguments' => [$userName],
			'--config' => $this->tempDir . '/manticore.conf',
			]
		);
		$output = $this->commandTester->getDisplay();
		$this->assertStringContainsString("ERROR: User '$userName' does not exist", $output);
		$this->assertStringNotContainsString('NOTICE: Authentication is not enabled', $output);
		$this->assertEquals(1, $this->commandTester->getStatusCode());
	}

	/**
	 * Tests adding a permission with missing arguments.
	 */
	public function testAddPermissionMissingArguments(): void {
		$this->commandTester->execute(
			[
			'operation' => 'permission add',
			'arguments' => ['--user', 'testuser'],
			'--config' => $this->tempDir . '/manticore.conf',
			]
		);
		$output = $this->commandTester->getDisplay();
		$this->assertStringContainsString(
			'ERROR: Missing required arguments: '.
			'--user, --action, --target, --allow', $output
		);
		$this->assertStringNotContainsString('NOTICE: Authentication is not enabled', $output);
		$this->assertEquals(1, $this->commandTester->getStatusCode());
	}

	/**
	 * Tests adding a permission with an invalid allow value.
	 */
	public function testAddPermissionInvalidAllowValue(): void {
		$this->commandTester->execute(
			[
			'operation' => 'permission add',
			'arguments' => [
				'--user', 'testuser',
				'--action', 'read',
				'--target', '*',
				'--allow', 'invalid',
			],
			'--config' => $this->tempDir . '/manticore.conf',
			]
		);
		$output = $this->commandTester->getDisplay();
		$this->assertStringContainsString('ERROR: --allow must be true or false', $output);
		$this->assertStringNotContainsString('NOTICE: Authentication is not enabled', $output);
		$this->assertEquals(1, $this->commandTester->getStatusCode());
	}

	/**
	 * Tests deleting a permission with missing arguments.
	 */
	public function testDeletePermissionMissingArguments(): void {
		$this->commandTester->execute(
			[
			'operation' => 'permission delete',
			'arguments' => ['--user', 'testuser'],
			'--config' => $this->tempDir . '/manticore.conf',
			]
		);
		$output = $this->commandTester->getDisplay();
		$this->assertStringContainsString('ERROR: Missing required arguments: --user, --action, --target', $output);
		$this->assertStringNotContainsString('NOTICE: Authentication is not enabled', $output);
		$this->assertEquals(1, $this->commandTester->getStatusCode());
	}

	/**
	 * Tests adding a permission with an invalid user.
	 */
	public function testAddPermissionInvalidUser(): void {
		$userName = 'testuser';

		// Create temporary auth setup
		['configPath' => $configPath] = $this->createTempAuthSetup($this->tempDir);

		$this->setupManticoreCommandWithServices(HttpServiceMocker::create(), new AuthService());

		$this->commandTester->execute(
			[
			'operation' => 'permission add',
			'arguments' => [
				'--user', $userName,
				'--action', 'read',
				'--target', '*',
				'--allow', 'true',
			],
			'--config' => $configPath,
			]
		);
		$output = $this->commandTester->getDisplay();
		$this->assertStringContainsString("ERROR: User '$userName' does not exist", $output);
		$this->assertStringNotContainsString('NOTICE: Authentication is not enabled', $output);
		$this->assertEquals(1, $this->commandTester->getStatusCode());
	}

	/**
	 * Tests deleting a permission with an invalid user.
	 */
	public function testDeletePermissionInvalidUser(): void {
		$userName = 'testuser';

		// Create temporary auth file with no users
		$authPath = $this->tempDir . '/auth.json';
		$jsonData = json_encode(['users' => [], 'permissions' => []]);
		if ($jsonData === false) {
			$this->fail('Failed to encode auth data');
		}
		$this->filesystem->dumpFile(
			$authPath,
			$jsonData
		);
		$this->filesystem->chmod($authPath, 0600);

		// Create config file pointing to our auth file
		$configPath = $this->tempDir . '/manticore.conf';
		$this->filesystem->dumpFile(
			$configPath,
			<<<EOT
searchd {
    listen = 127.0.0.1:9308:http
    auth = {$authPath}
}
EOT
		);

		$this->setupManticoreCommandWithServices(HttpServiceMocker::create(), new AuthService());

		$this->commandTester->execute(
			[
			'operation' => 'permission delete',
			'arguments' => [
				'--user', $userName,
				'--action', 'read',
				'--target', '*',
			],
			'--config' => $configPath,
			]
		);
		$output = $this->commandTester->getDisplay();
		$this->assertStringContainsString("ERROR: User '$userName' does not exist", $output);
		$this->assertStringNotContainsString('NOTICE: Authentication is not enabled', $output);
		$this->assertEquals(1, $this->commandTester->getStatusCode());
	}

	/**
	 * Tests an invalid command.
	 */
	public function testInvalidCommand(): void {
		$this->commandTester->execute(
			[
			'operation' => 'invalid command',
			'--config' => $this->tempDir . '/manticore.conf',
			]
		);
		$output = $this->commandTester->getDisplay();
		$this->assertStringContainsString("ERROR: Unknown command 'invalid command'", $output);
		$this->assertStringNotContainsString('NOTICE: Authentication is not enabled', $output);
		$this->assertEquals(1, $this->commandTester->getStatusCode());
	}

	/**
	 * Tests lock failure when adding a user.
	 */
	public function testAddUserLockFailure(): void {
		$authService = $this->createMock(AuthService::class);
		$authService->method('initializePaths'); // No return value for void method
		$authService->method('getHttpPort')->willReturn('127.0.0.1:9308');
		$authService->method('isAuthEnabled')->willReturn(true);
		$authService->method('addUser')->willReturn(1);
		$authService->method('acquireLock')->willReturnCallback(
			function ($output) {
				$output->writeln(
					"ERROR: Unable to acquire lock at '/tmp/auth.lock'. ".
					'Another process might be modifying authentication data. Please try again later.'
				);
				return false;
			}
		);
		$this->setupManticoreCommandWithServices(HttpServiceMocker::create(), $authService);

		$this->commandTester->setInputs(['secret_password']);
		$this->commandTester->execute(
			[
			'operation' => 'user add',
			'arguments' => ['testuser'],
			'--config' => $this->tempDir . '/manticore.conf',
			]
		);
		$output = $this->commandTester->getDisplay();
		$this->assertStringContainsString('ERROR: Unable to acquire lock', $output);
		$this->assertStringNotContainsString('NOTICE: Authentication is not enabled', $output);
		$this->assertEquals(1, $this->commandTester->getStatusCode());
	}


}

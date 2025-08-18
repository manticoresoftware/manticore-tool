<?php declare(strict_types=1);

namespace Manticore\Tests\Error;

use Manticore\Service\AuthService;
use Manticore\Tests\Mockers\AuthServiceMocker;
use Manticore\Tests\Mockers\HttpServiceMocker;
use Manticore\Tests\Mockers\ManticoreCommandTestTrait;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;

/**
 * Simplified error tests using clean mockers.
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
		$this->commandTester->execute([
			'operation' => 'user add',
			'--config' => $this->tempDir . '/manticore.conf',
		]);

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

		$this->commandTester->execute([
			'operation' => 'user add',
			'arguments' => [$username],
			'--config' => $this->tempDir . '/manticore.conf',
		]);

		$output = $this->commandTester->getDisplay();
		$this->assertStringContainsString("Added user '{$username}'", $output);
		$this->assertEquals(0, $this->commandTester->getStatusCode());
	}

	/**
	 * Tests adding a user with an empty password.
	 */
	public function testAddUserEmptyPassword(): void {
        $username = 'testuser';
        $this->commandTester->setInputs([""]);
		$this->commandTester->execute(
			[
			'operation' => 'user add',
			'arguments' => [$username],
			'--config' => $this->tempDir . '/manticore.conf',
			]
		);
		$output = $this->commandTester->getDisplay();
        $this->assertStringContainsString("ERROR: Password cannot be empty", $output);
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
		$authData = json_decode(file_get_contents($authPath), true);
		$this->assertCount(1, $authData['users']);
		$this->assertSame('testuser', $authData['users'][0]['username']);
	}

	/**
	 * Tests generating a token for a non-existing user.
	 */
	public function testGenerateTokenNonExistingUser(): void {
         $userName = 'testuser222';

         // Create a mock that fails for non-existing user
         $authService = $this->authMocker->createWithErrors([
             'generateUserToken' => function($username, $output) {
                 if ($username === 'testuser222') {
                     $output->writeln("ERROR: User '{$username}' does not exist.");
                     return ['status' => 1, 'token' => ''];
                 }
                 return ['status' => 0, 'token' => 'test_token'];
             }
         ]);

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
		$authService = $this->authMocker->createWithErrors([
			'updatePassword' => function($username, $password, $output) {
				if ($username === 'testuser') {
					$output->writeln("ERROR: User '{$username}' does not exist.");
					return 1;
				}
				return 0;
			}
		]);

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
	 * Tests deleting a non-existing user.
	 */
	public function testDeleteNonExistingUser(): void {
		$userName = 'testuser';

		// Create a mock that fails for non-existing user
		$authService = $this->authMocker->createWithErrors([
			'deleteUser' => function($username, $output) {
				if ($username === 'testuser') {
					$output->writeln("ERROR: User '{$username}' does not exist.");
					return 1;
				}
				return 0;
			}
		]);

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
		$this->assertStringContainsString('ERROR: Missing required arguments: --user, --action, --target, --allow', $output);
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
		$this->filesystem->dumpFile(
			$authPath,
			json_encode(['users' => [], 'permissions' => []])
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
		$authService->method('acquireLock')->willReturnCallback(function($output) {
			$output->writeln("ERROR: Unable to acquire lock at '/tmp/auth.lock'. Another process might be modifying authentication data. Please try again later.");
			return false;
		});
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

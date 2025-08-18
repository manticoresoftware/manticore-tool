<?php declare(strict_types=1);

namespace Manticore\Tests\Functional;

use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\Response;
use Manticore\Command\ManticoreCommand;
use Manticore\Service\AuthService;
use Manticore\Service\HttpService;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Application;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Filesystem\Filesystem;

/**
 * Functional tests for complete command workflows in ManticoreCommand.
 * @covers \Manticore\Command\ManticoreCommand::execute
 * @covers \Manticore\Service\AuthService::addUser
 * @covers \Manticore\Service\AuthService::generateUserToken
 * @covers \Manticore\Service\AuthService::updatePassword
 * @covers \Manticore\Service\AuthService::deleteUser
 * @covers \Manticore\Service\AuthService::readAuthData
 * @covers \Manticore\Service\AuthService::addPermission
 * @covers \Manticore\Service\AuthService::deletePermission
 * @covers \Manticore\Service\AuthService::writeAuthData
 * @covers \Manticore\Service\AuthService::writeAuthTmp
 */
final class ManticoreCommandFunctionalTest extends TestCase
{
	private string $tempDir;
	private string $configPath;
	private string $authPath;
	private string $authTmpFile;
	private Filesystem $filesystem;
	private Application $application;
	private CommandTester $commandTester;

	protected function setUp(): void {
		$this->tempDir = sys_get_temp_dir() . '/manticore_test_' . uniqid();
		$this->configPath = $this->tempDir . '/manticore.conf';
		$this->authPath = $this->tempDir . '/auth.json';
		$this->authTmpFile = $this->tempDir . '/auth.tmp';
		$this->filesystem = new Filesystem();
		$this->filesystem->mkdir($this->tempDir);

		$this->filesystem->dumpFile(
			$this->configPath,
			<<<EOT
searchd {
    listen = 127.0.0.1:9308:http
    auth = true
}
EOT
		);

		$this->filesystem->dumpFile(
			$this->authPath,
			json_encode(
				[
				'users' => [],
				'permissions' => [],
				]
			)
		);
		$this->filesystem->chmod($this->authPath, 0600);

		$this->application = new Application();
		$mock = new MockHandler(
			[
			new Response(200, ['Content-Type' => 'application/json'], '{"error":"Authorization header field missed"}'),
			]
		);
		$handlerStack = HandlerStack::create($mock);
		$client = new \GuzzleHttp\Client(['handler' => $handlerStack]);
		$httpService = new HttpService($client);
		$command = new ManticoreCommand($httpService, new AuthService());
		$this->application->add($command);
		$this->commandTester = new CommandTester($this->application->find('manticore'));
	}

	protected function tearDown(): void {
		$this->filesystem->remove($this->tempDir);
	}

	public function testAddUserInteractive(): void {
		$this->commandTester->setInputs(['secret_password']);
		$this->commandTester->execute(
			[
			'operation' => 'user add',
			'arguments' => ['testuser'],
			'--config' => $this->configPath,
			]
		);
		$output = $this->commandTester->getDisplay();
		$this->assertStringContainsString('Successfully wrote to auth file', $output);
		$this->assertSame(0, $this->commandTester->getStatusCode());

		$authData = json_decode(file_get_contents($this->authPath), true);
		$this->assertCount(1, $authData['users']);
		$this->assertSame('testuser', $authData['users'][0]['username']);
		$this->assertSame(0600, fileperms($this->authPath) & 0777, 'auth.json should have 0600 permissions');
	}

	public function testGenerateToken(): void {
		$this->commandTester->setInputs(['secret_password']);
		$this->commandTester->execute(
			[
			'operation' => 'user add',
			'arguments' => ['testuser'],
			'--config' => $this->configPath,
			]
		);
		$this->commandTester->execute(
			[
			'operation' => 'user token',
			'arguments' => ['testuser'],
			'--config' => $this->configPath,
			]
		);
		$output = $this->commandTester->getDisplay();
		$this->assertStringContainsString('Generated token for \'testuser\':', $output);
		$this->assertSame(0, $this->commandTester->getStatusCode());

		$authData = json_decode(file_get_contents($this->authPath), true);
		$this->assertCount(1, $authData['users']);
		$this->assertSame('testuser', $authData['users'][0]['username']);
	}

	public function testUpdatePassword(): void {
		$this->commandTester->setInputs(['secret_password']);
		$this->commandTester->execute(
			[
			'operation' => 'user add',
			'arguments' => ['testuser'],
			'--config' => $this->configPath,
			]
		);
		$this->commandTester->setInputs(['new_password']);
		$this->commandTester->execute(
			[
			'operation' => 'user password',
			'arguments' => ['testuser'],
			'--config' => $this->configPath,
			]
		);
		$output = $this->commandTester->getDisplay();
		$this->assertStringContainsString('Successfully wrote to auth file', $output);
		$this->assertSame(0, $this->commandTester->getStatusCode());

		$authData = json_decode(file_get_contents($this->authPath), true);
		$this->assertCount(1, $authData['users']);
		$this->assertSame('testuser', $authData['users'][0]['username']);
	}

	public function testDeleteUser(): void {
		$this->commandTester->setInputs(['secret_password']);
		$this->commandTester->execute(
			[
			'operation' => 'user add',
			'arguments' => ['testuser'],
			'--config' => $this->configPath,
			]
		);
		$this->commandTester->execute(
			[
			'operation' => 'user delete',
			'arguments' => ['testuser'],
			'--config' => $this->configPath,
			]
		);
		$output = $this->commandTester->getDisplay();
		$this->assertStringContainsString('Successfully wrote to auth file', $output);
		$this->assertSame(0, $this->commandTester->getStatusCode());

		$authData = json_decode(file_get_contents($this->authPath), true);
		$this->assertEmpty($authData['users']);
	}

	public function testListUsers(): void {
		$this->commandTester->setInputs(['secret_password']);
		$this->commandTester->execute(
			[
			'operation' => 'user add',
			'arguments' => ['testuser'],
			'--config' => $this->configPath,
			]
		);
		$this->commandTester->execute(
			[
			'operation' => 'user list',
			'--config' => $this->configPath,
			]
		);
		$output = $this->commandTester->getDisplay();
		$this->assertStringContainsString('| testuser    |', $output);
		$this->assertSame(0, $this->commandTester->getStatusCode());
	}

	public function testAddPermission(): void {
		$this->commandTester->setInputs(['secret_password']);
		$this->commandTester->execute(
			[
			'operation' => 'user add',
			'arguments' => ['testuser'],
			'--config' => $this->configPath,
			]
		);
		$this->commandTester->execute(
			[
			'operation' => 'permission add',
			'--config' => $this->configPath,
			'arguments' => [
				'--user', 'testuser',
				'--action', 'read',
				'--target', '*',
				'--allow', 'true',
			],
			]
		);
		$output = $this->commandTester->getDisplay();
		$this->assertStringContainsString('Successfully wrote to auth file', $output);
		$this->assertSame(0, $this->commandTester->getStatusCode());

		$authData = json_decode(file_get_contents($this->authPath), true);
		$this->assertCount(1, $authData['permissions']);
		$this->assertSame('testuser', $authData['permissions'][0]['username']);
		$this->assertSame('read', $authData['permissions'][0]['action']);
		$this->assertSame('*', $authData['permissions'][0]['target']);
		$this->assertTrue($authData['permissions'][0]['allow']);
	}

	public function testDeletePermission(): void {
		$this->commandTester->setInputs(['secret_password']);
		$this->commandTester->execute(
			[
			'operation' => 'user add',
			'arguments' => ['testuser'],
			'--config' => $this->configPath,
			]
		);
		$this->commandTester->execute(
			[
			'operation' => 'permission add',
			'--config' => $this->configPath,
			'arguments' => [
				'--user', 'testuser',
				'--action', 'read',
				'--target', '*',
				'--allow', 'true',
			],
			]
		);
		$this->commandTester->execute(
			[
			'operation' => 'permission delete',
			'--config' => $this->configPath,
			'arguments' => [
				'--user', 'testuser',
				'--action', 'read',
				'--target', '*',
			],
			]
		);
		$output = $this->commandTester->getDisplay();
		$this->assertStringContainsString('Successfully wrote to auth file', $output);
		$this->assertSame(0, $this->commandTester->getStatusCode());

		$authData = json_decode(file_get_contents($this->authPath), true);
		$this->assertEmpty($authData['permissions']);
	}

	public function testListPermissions(): void {
		$this->commandTester->setInputs(['secret_password']);
		$this->commandTester->execute(
			[
			'operation' => 'user add',
			'arguments' => ['testuser'],
			'--config' => $this->configPath,
			]
		);
		$this->commandTester->execute(
			[
			'operation' => 'permission add',
			'--config' => $this->configPath,
			'arguments' => [
				'--user', 'testuser',
				'--action', 'read',
				'--target', '*',
				'--allow', 'true',
			],
			]
		);
		$this->commandTester->execute(
			[
			'operation' => 'permission list',
			'--config' => $this->configPath,
			]
		);
		$output = $this->commandTester->getDisplay();
		$this->assertStringContainsString('| testuser    | read   | *             | true  | null                     |', $output);
		$this->assertSame(0, $this->commandTester->getStatusCode());
	}

	public function testListUsersRTMode(): void {
		$this->filesystem->dumpFile(
			$this->authTmpFile,
			json_encode(
				[
				'users' => [
					[
						'username' => 'testuser',
						'salt' => '123',
						'hashes' => ['password_sha1_no_salt' => '*'],
					],
				],
				'permissions' => [],
				]
			)
		);
		$this->filesystem->chmod($this->authTmpFile, 0600);
		$this->commandTester->execute(
			[
			'operation' => 'user list',
			'--config' => $this->configPath,
			]
		);
		$output = $this->commandTester->getDisplay();
		$this->assertStringContainsString('| testuser    |', $output);
		$this->assertSame(0, $this->commandTester->getStatusCode());
		$this->assertSame(0600, fileperms($this->authTmpFile) & 0777, 'auth.tmp should have 0600 permissions');
	}

	public function testAddPermissionRTMode(): void {
		// Pre-populate auth.tmp with existing user data to simulate RT mode
		$this->filesystem->dumpFile(
			$this->authTmpFile,
			json_encode([
				'users' => [
					[
						'username' => 'testuser',
						'salt' => '123',
						'hashes' => ['password_sha1_no_salt' => '*'],
					],
				],
				'permissions' => [],
			])
		);
		$this->filesystem->chmod($this->authTmpFile, 0600);

		$this->commandTester->execute(
			[
			'operation' => 'permission add',
			'--config' => $this->configPath,
			'arguments' => [
				'--user', 'testuser',
				'--action', 'read',
				'--target', '*',
				'--allow', 'true',
			],
			]
		);
		$output = $this->commandTester->getDisplay();
		$this->assertStringContainsString('Successfully wrote to temporary auth file', $output);
		$this->assertStringContainsString('Buddy successfully processed the update', $output);
		$this->assertSame(0, $this->commandTester->getStatusCode());
		// auth.tmp is removed after successful processing in RT mode
	}
}

<?php declare(strict_types=1);

namespace Manticore\Tests\Unit;

use Manticore\Service\AuthService;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Output\NullOutput;
use Symfony\Component\Filesystem\Filesystem;

/**
 * Unit tests for isolated methods of the Manticore services.
 * @covers \Manticore\Service\AuthService::__construct
 * @covers \Manticore\Service\AuthService::initializePaths
 * @covers \Manticore\Service\AuthService::parseHttpPort
 * @covers \Manticore\Service\AuthService::checkAuthEnabled
 * @covers \Manticore\Service\AuthService::getHttpPort
 * @covers \Manticore\Service\AuthService::isAuthEnabled
 * @covers \Manticore\Service\AuthService::findDefaultConfig
 * @covers \Manticore\Service\AuthService::readAuthData
 * @covers \Manticore\Service\AuthService::writeAuthData
 * @covers \Manticore\Service\AuthService::readAuthTmp
 * @covers \Manticore\Service\AuthService::writeAuthTmp
 * @covers \Manticore\Service\AuthService::generateSalt
 * @covers \Manticore\Service\AuthService::generateToken
 * @covers \Manticore\Service\AuthService::generateUserToken
 * @covers \Manticore\Service\AuthService::hashPassword
 * @covers \Manticore\Service\AuthService::checkPermissionConflict
 */
final class ManticoreCommandUnitTest extends TestCase
{
	private string $tempDir;
	private string $configPath;
	private Filesystem $filesystem;
	private NullOutput $output;

	/**
	 * Sets up the test environment by creating a temporary directory and configuration file.
	 */
	protected function setUp(): void {
		$this->tempDir = sys_get_temp_dir() . '/manticore_test_' . uniqid();
		$this->configPath = $this->tempDir . '/manticore.conf';
		$this->filesystem = new Filesystem();
		$this->output = new NullOutput();
		$this->filesystem->mkdir($this->tempDir);
	}

	/**
	 * Cleans up the test environment by removing the temporary directory.
	 */
	protected function tearDown(): void {
		$this->filesystem->remove($this->tempDir);
	}

	/**
	 * Tests parsing the HTTP port from a configuration file.
	 */
	public function testParseHttpPort(): void {
		$this->filesystem->dumpFile(
			$this->configPath,
			<<<EOT
searchd {
    listen = 127.0.0.1:9308:http
    auth = true
}
EOT
		);

		$authService = new AuthService();
		$authService->initializePaths($this->configPath, $this->output);
		$port = $authService->getHttpPort();
		$this->assertSame('127.0.0.1:9308', $port);
	}

	/**
	 * Tests parsing the HTTP port when no HTTP listener is specified.
	 */
	public function testParseHttpPortMissing(): void {
		$this->filesystem->dumpFile(
			$this->configPath,
			<<<EOT
searchd {
    listen = 127.0.0.1:9306:mysql
    auth = true
}
EOT
		);

		$authService = new AuthService();
		$authService->initializePaths($this->configPath, $this->output);
		$port = $authService->getHttpPort();
		$this->assertSame('127.0.0.1:9308', $port);
	}

	/**
	 * Tests checking if authentication is enabled in the configuration file.
	 */
	public function testCheckAuthEnabled(): void {
		$this->filesystem->dumpFile(
			$this->configPath,
			<<<EOT
searchd {
    listen = 127.0.0.1:9308:http
    auth = true
}
EOT
		);

		$authService = new AuthService();
		$authService->initializePaths($this->configPath, $this->output);
		$this->assertTrue($authService->isAuthEnabled());

		$this->filesystem->dumpFile(
			$this->configPath,
			<<<EOT
searchd {
    listen = 127.0.0.1:9308:http
    auth = false
}
EOT
		);
		$authService = new AuthService();
		$authService->initializePaths($this->configPath, $this->output);
		$this->assertFalse($authService->isAuthEnabled());

		$this->filesystem->dumpFile(
			$this->configPath,
			<<<EOT
searchd {
    listen = 127.0.0.1:9308:http
}
EOT
		);
		$authService = new AuthService();
		$authService->initializePaths($this->configPath, $this->output);
		$this->assertFalse($authService->isAuthEnabled());
	}

	/**
	 * Tests generating a random salt.
	 */
	public function testGenerateSalt(): void {
		$authService = new AuthService();
		$reflection = new \ReflectionClass($authService);
		$method = $reflection->getMethod('generateSalt');
		$method->setAccessible(true);
		$salt = $method->invoke($authService);
		$this->assertIsString($salt);
		$this->assertSame(40, strlen($salt));
		$this->assertMatchesRegularExpression('/^[a-f0-9]+$/', $salt);
	}

	/**
	 * Tests generating a random token.
	 */
	public function testGenerateToken(): void {
		$authService = new AuthService();
		$reflection = new \ReflectionClass($authService);
		$method = $reflection->getMethod('generateToken');
		$method->setAccessible(true);
		$token = $method->invoke($authService);
		$this->assertIsString($token);
		$this->assertSame(64, strlen($token));
		$this->assertMatchesRegularExpression('/^[a-f0-9]+$/', $token);
	}

	/**
	 * Tests generating a user token.
	 */
	public function testGenerateUserToken(): void {
		$jsonData = json_encode(
			[
				'users' => [
					[
						'username' => 'testuser',
						'salt' => '1234567890abcdef1234567890abcdef12345678',
						'hashes' => [
							'password_sha1_no_salt' => '*',
							'password_sha256' => '*',
							'bearer_sha256' => '*',
						],
					],
				],
				'permissions' => [],
			]
		);
		$this->assertIsString($jsonData);
		$this->filesystem->dumpFile(
			$this->tempDir . '/auth.json',
			$jsonData
		);
		$this->filesystem->chmod($this->tempDir . '/auth.json', 0600);

		$authService = new AuthService();
		$authService->initializePaths($this->tempDir . '/manticore.conf', $this->output);
		$reflection = new \ReflectionClass($authService);
		$property = $reflection->getProperty('authPath');
		$property->setAccessible(true);
		$property->setValue($authService, $this->tempDir . '/auth.json');

		$result = $authService->generateUserToken('testuser', $this->output);
		$this->assertSame(\Symfony\Component\Console\Command\Command::SUCCESS, $result['status']);
		$this->assertSame(64, strlen($result['token']));
		$this->assertMatchesRegularExpression('/^[a-f0-9]+$/', $result['token']);
	}

	/**
	 * Tests generating password hashes.
	 */
	public function testHashPassword(): void {
		$authService = new AuthService();
		$reflection = new \ReflectionClass($authService);
		$method = $reflection->getMethod('hashPassword');
		$method->setAccessible(true);
		$hashes = $method->invoke($authService, 'testpassword', '1234567890abcdef1234567890abcdef12345678');
		$this->assertIsArray($hashes);
		$this->assertArrayHasKey('password_sha1_no_salt', $hashes);
		$this->assertArrayHasKey('password_sha256', $hashes);
		$this->assertArrayHasKey('bearer_sha256', $hashes);
		$this->assertSame(sha1('testpassword'), $hashes['password_sha1_no_salt']);
		$this->assertSame(
			hash('sha256', '1234567890abcdef1234567890abcdef12345678testpassword'),
			$hashes['password_sha256']
		);
	}

	/**
	 * Tests checking for permission conflicts.
	 */
	public function testCheckPermissionConflict(): void {
		$authService = new AuthService();
		$reflection = new \ReflectionClass($authService);
		$method = $reflection->getMethod('checkPermissionConflict');
		$method->setAccessible(true);

		$permissions = [
			['username' => 'testuser', 'action' => 'read', 'target' => '*', 'allow' => true],
		];
		$output = $this->createMock(\Symfony\Component\Console\Output\OutputInterface::class);
		$output->expects($this->once())->method('writeln')->with($this->stringContains('WARNING: This rule conflicts'));

		$result = $method->invoke(
			$authService,
			$permissions,
			'testuser',
			'read',
			'*',
			false,
			$output
		);
		$this->assertTrue($result);
	}

	/**
	 * Tests checking for permission conflicts with wildcard vs specific targets.
	 */
	public function testCheckPermissionConflictWildcardVsSpecific(): void {
		$authService = new AuthService();
		$reflection = new \ReflectionClass($authService);
		$method = $reflection->getMethod('checkPermissionConflict');
		$method->setAccessible(true);

		$permissions = [
			['username' => 'testuser', 'action' => 'read', 'target' => '*', 'allow' => true],
			['username' => 'testuser', 'action' => 'read', 'target' => 'table/mytable', 'allow' => false],
		];
		$output = $this->createMock(\Symfony\Component\Console\Output\OutputInterface::class);
		$output->expects($this->once())->method('writeln')
			->with($this->stringContains('WARNING: This rule conflicts'));

		$result = $method->invoke(
			$authService,
			$permissions,
			'testuser',
			'read',
			'table/mytable',
			true,
			$output
		);
		$this->assertTrue($result);
	}

	/**
	 * Tests checking for permission conflicts with a budget.
	 */
	public function testCheckPermissionConflictWithBudget(): void {
		$authService = new AuthService();
		$reflection = new \ReflectionClass($authService);
		$method = $reflection->getMethod('checkPermissionConflict');
		$method->setAccessible(true);

		$permissions = [
			[
				'username' => 'testuser',
				'action' => 'read',
				'target' => '*',
				'allow' => true,
				'budget' => ['queries_per_minute' => 1000],
			],
		];
		$output = $this->createMock(\Symfony\Component\Console\Output\OutputInterface::class);
		$output->expects($this->once())->method('writeln')
			->with($this->stringContains('WARNING: This rule conflicts'));

		$result = $method->invoke(
			$authService,
			$permissions,
			'testuser',
			'read',
			'*',
			false,
			$output
		);
		$this->assertTrue($result);
	}

	/**
	 * Tests finding default configuration file.
	 */
	public function testFindDefaultConfig(): void {
		$authService = new AuthService();
		$reflection = new \ReflectionClass($authService);
		$method = $reflection->getMethod('findDefaultConfig');
		$method->setAccessible(true);

		// Test with no config files found (should throw exception)
		$this->expectException(\RuntimeException::class);
		$this->expectExceptionMessage('No configuration file found in default locations');
		$method->invoke($authService);
	}

	/**
	 * Tests reading auth data from temporary file (RT mode).
	 */
	public function testReadAuthTmp(): void {
		// Create a temporary auth file with test data
		$jsonData = json_encode(
			[
			'users' => [['username' => 'testuser', 'salt' => 'salt', 'hashes' => []]],
			'permissions' => [],
			]
		);
		$this->assertIsString($jsonData);
		$this->filesystem->dumpFile(
			$this->tempDir . '/auth.tmp',
			$jsonData
		);
		$this->filesystem->chmod($this->tempDir . '/auth.tmp', 0600);

		$authService = new AuthService();
		$reflection = new \ReflectionClass($authService);
		$method = $reflection->getMethod('readAuthTmp');
		$method->setAccessible(true);

		// Set the authTmpFile property
		$property = $reflection->getProperty('authTmpFile');
		$property->setAccessible(true);
		$property->setValue($authService, $this->tempDir . '/auth.tmp');

		$result = $method->invoke($authService, $this->output, 1);
		$this->assertIsArray($result);
		$this->assertArrayHasKey('users', $result);
		$this->assertArrayHasKey('permissions', $result);
		$this->assertCount(1, $result['users']);
		$this->assertSame('testuser', $result['users'][0]['username']);
	}

	/**
	 * Tests writing auth data to temporary file (RT mode).
	 */
	public function testWriteAuthTmp(): void {
		$testData = [
			'users' => [['username' => 'testuser', 'salt' => 'salt', 'hashes' => []]],
			'permissions' => [],
		];

		$authService = new AuthService();
		$reflection = new \ReflectionClass($authService);

		// Set the authTmpFile property
		$property = $reflection->getProperty('authTmpFile');
		$property->setAccessible(true);
		$property->setValue($authService, $this->tempDir . '/auth.tmp');

		$method = $reflection->getMethod('writeAuthTmp');
		$method->setAccessible(true);

		$result = $method->invoke($authService, $testData, $this->output, 1);
		$this->assertSame(\Symfony\Component\Console\Command\Command::SUCCESS, $result);

		// The file is removed after timeout since no Buddy processes it
		// Just verify the method completed successfully
	}
}

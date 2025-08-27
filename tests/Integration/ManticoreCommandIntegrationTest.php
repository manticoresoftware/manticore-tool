<?php declare(strict_types=1);

namespace Manticore\Tests\Integration;

use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;
use Manticore\Service\AuthService;
use Manticore\Service\HttpService;

use PHPUnit\Framework\TestCase;
use ReflectionClass;
use Symfony\Component\Console\Output\NullOutput;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Filesystem\Filesystem;

/**
 * Integration tests for external system interactions in Manticore services.
 * @covers \Manticore\Service\HttpService::__construct
 * @covers \Manticore\Service\HttpService::isManticoreRunning
 * @covers \Manticore\Service\AuthService::__construct
 * @covers \Manticore\Service\AuthService::initializePaths
 * @covers \Manticore\Service\AuthService::getHttpPort
 * @covers \Manticore\Service\AuthService::isAuthEnabled
 * @covers \Manticore\Service\AuthService::parseHttpPort
 * @covers \Manticore\Service\AuthService::checkAuthEnabled
 * @covers \Manticore\Service\AuthService::acquireLock
 * @covers \Manticore\Service\AuthService::releaseLock
 * @covers \Manticore\Service\AuthService::readAuthTmp
 */
final class ManticoreCommandIntegrationTest extends TestCase
{
	private string $tempDir;
	private string $configPath;
	private Filesystem $filesystem;
	private NullOutput $output;

	protected function setUp(): void {
		$this->tempDir = sys_get_temp_dir() . '/manticore_test_' . uniqid();
		$this->configPath = $this->tempDir . '/manticore.conf';
		$this->filesystem = new Filesystem();
		$this->output = new NullOutput();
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
	}

	protected function tearDown(): void {
		$this->filesystem->remove($this->tempDir);
	}

	public function testManticoreRunningStatus200(): void {
		$mock = new MockHandler(
			[
			new Response(200, ['Content-Type' => 'application/json'], '{"status":"ok"}'),
			]
		);
		$handlerStack = HandlerStack::create($mock);
		$client = new \GuzzleHttp\Client(['handler' => $handlerStack]);
		$httpService = new HttpService($client);

		$output = $this->createMock(OutputInterface::class);
		$output->expects($this->never())->method('writeln');

		$result = $httpService->isManticoreRunning('127.0.0.1:9308', $output);
		$this->assertTrue($result);
	}

	public function testManticoreRunningStatus400(): void {
		$mock = new MockHandler(
			[
			new Response(400, ['Content-Type' => 'application/json'], '{"error":"Bad request"}'),
			]
		);
		$handlerStack = HandlerStack::create($mock);
		$client = new \GuzzleHttp\Client(['handler' => $handlerStack]);
		$httpService = new HttpService($client);

		$output = $this->createMock(OutputInterface::class);
		$output->expects($this->never())->method('writeln');

		$result = $httpService->isManticoreRunning('127.0.0.1:9308', $output);
		$this->assertTrue($result);
	}

	public function testManticoreRunningStatus401(): void {
		$mock = new MockHandler(
			[
			new Response(401, ['Content-Type' => 'application/json'], '{"error":"Unauthorized"}'),
			]
		);
		$handlerStack = HandlerStack::create($mock);
		$client = new \GuzzleHttp\Client(['handler' => $handlerStack]);
		$httpService = new HttpService($client);

		$output = $this->createMock(OutputInterface::class);
		$output->expects($this->once())
			->method('writeln')
			->with($this->stringContains('Unexpected HTTP status code from Manticore: 401'));

		$result = $httpService->isManticoreRunning('127.0.0.1:9308', $output);
		$this->assertFalse($result);
	}

	public function testManticoreRunningStatus403(): void {
		$mock = new MockHandler(
			[
			new Response(403, ['Content-Type' => 'application/json'], '{"error":"Forbidden"}'),
			]
		);
		$handlerStack = HandlerStack::create($mock);
		$client = new \GuzzleHttp\Client(['handler' => $handlerStack]);
		$httpService = new HttpService($client);

		$output = $this->createMock(OutputInterface::class);
		$output->expects($this->once())
			->method('writeln')
			->with($this->stringContains('Unexpected HTTP status code from Manticore: 403'));

		$result = $httpService->isManticoreRunning('127.0.0.1:9308', $output);
		$this->assertFalse($result);
	}

	public function testManticoreRunningStatus429(): void {
		$mock = new MockHandler(
			[
			new Response(429, ['Content-Type' => 'application/json'], '{"error":"Too many requests"}'),
			]
		);
		$handlerStack = HandlerStack::create($mock);
		$client = new \GuzzleHttp\Client(['handler' => $handlerStack]);
		$httpService = new HttpService($client);

		$output = $this->createMock(OutputInterface::class);
		$output->expects($this->once())
			->method('writeln')
			->with($this->stringContains('Unexpected HTTP status code from Manticore: 429'));

		$result = $httpService->isManticoreRunning('127.0.0.1:9308', $output);
		$this->assertFalse($result);
	}

	public function testManticoreNotRunning(): void {
		$mock = new MockHandler(
			[
			new \GuzzleHttp\Exception\RequestException(
				'Connection refused',
				new Request('GET', 'http://127.0.0.1:9308/')
			),
			]
		);
		$handlerStack = HandlerStack::create($mock);
		$client = new \GuzzleHttp\Client(['handler' => $handlerStack]);
		$httpService = new HttpService($client);

		$output = $this->createMock(OutputInterface::class);
		$output->expects($this->once())
			->method('writeln')
			->with($this->stringContains('Failed to connect to Manticore'));

		$result = $httpService->isManticoreRunning('127.0.0.1:9308', $output);
		$this->assertFalse($result);
	}

	public function testAcquireLock(): void {
		$authService = new AuthService();
		$authService->initializePaths($this->configPath, $this->output);
		$output = $this->createMock(OutputInterface::class);
		$output->expects($this->never())->method('writeln');

		$reflection = new ReflectionClass($authService);
		$method = $reflection->getMethod('acquireLock');
		$method->setAccessible(true);
		$lockHandle = $method->invoke($authService, $output);
		$this->assertNotFalse($lockHandle);

		$releaseMethod = $reflection->getMethod('releaseLock');
		$releaseMethod->setAccessible(true);
		$releaseMethod->invoke($authService, $lockHandle);
	}

	/**
	 * @throws \ReflectionException
	 */
	public function testLockFailure(): void {
		$lockFile = $this->tempDir . '/auth.lock';
		$lockHandle = fopen($lockFile, 'w');

		if ($lockHandle === false) {
			$this->fail('Unable to create lock file');
		}
		flock($lockHandle, LOCK_EX);

		$authService = new AuthService();
		$authService->initializePaths($this->configPath, $this->output);
		$output = $this->createMock(OutputInterface::class);
		$output->expects($this->once())
			->method('writeln')
			->with($this->stringContains('ERROR: Unable to acquire lock'));

		$reflection = new ReflectionClass($authService);
		$property = $reflection->getProperty('lockFile');
		$property->setAccessible(true);
		$property->setValue($authService, $lockFile);

		$method = $reflection->getMethod('acquireLock');
		$method->setAccessible(true);
		$result = $method->invoke($authService, $output);
		$this->assertNull($result);

		flock($lockHandle, LOCK_UN);
		fclose($lockHandle);
	}

	public function testReadAuthTmpShortTimeout(): void {
		$authService = new AuthService();
		$authService->initializePaths($this->configPath, $this->output);
		$output = $this->createMock(OutputInterface::class);
		$output->expects($this->once())
			->method('writeln')
			->with($this->stringContains('ERROR: Timeout waiting for Manticore Buddy'));

		$reflection = new ReflectionClass($authService);
		$property = $reflection->getProperty('authTmpFile');
		$property->setAccessible(true);
		$property->setValue($authService, $this->tempDir . '/auth.tmp');
		$this->filesystem->touch($this->tempDir . '/auth.tmp');
		$this->filesystem->chmod($this->tempDir . '/auth.tmp', 0600);

		$method = $reflection->getMethod('readAuthTmp');
		$method->setAccessible(true);
		$result = $method->invoke($authService, $output, 1);
		$this->assertSame(['users' => [], 'permissions' => []], $result);
		$this->assertFileDoesNotExist($this->tempDir . '/auth.tmp');
	}
}

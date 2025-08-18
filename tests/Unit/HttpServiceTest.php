<?php declare(strict_types=1);

namespace Manticore\Tests\Unit;

use GuzzleHttp\ClientInterface;
use GuzzleHttp\Exception\RequestException;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;
use Manticore\Service\HttpService;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Output\NullOutput;

/**
 * Unit tests for HttpService.
 * @covers \Manticore\Service\HttpService
 */
final class HttpServiceTest extends TestCase
{
	private NullOutput $output;

	protected function setUp(): void {
		$this->output = new NullOutput();
	}

	/**
	 * Tests isManticoreRunning with HTTP 200 response.
	 */
  	public function testIsManticoreRunningStatus200(): void {
		$mock = new MockHandler(
			[
			new Response(200, ['Content-Type' => 'application/json'], '{"status":"ok"}'),
			]
		);
		$handlerStack = HandlerStack::create($mock);
		$client = new \GuzzleHttp\Client(['handler' => $handlerStack]);
		$httpService = new HttpService($client);

		$result = $httpService->isManticoreRunning('127.0.0.1:9308', $this->output);
		$this->assertTrue($result);
	}

	/**
	 * Tests isManticoreRunning with HTTP 400 response.
	 */
  	public function testIsManticoreRunningStatus400(): void {
		$mock = new MockHandler(
			[
			new Response(400, ['Content-Type' => 'application/json'], '{"error":"Bad request"}'),
			]
		);
		$handlerStack = HandlerStack::create($mock);
		$client = new \GuzzleHttp\Client(['handler' => $handlerStack]);
		$httpService = new HttpService($client);

		$result = $httpService->isManticoreRunning('127.0.0.1:9308', $this->output);
		$this->assertTrue($result);
	}

	/**
	 * Tests isManticoreRunning with HTTP 401 response.
	 */
  	public function testIsManticoreRunningStatus401(): void {
		$mock = new MockHandler(
			[
			new Response(401, ['Content-Type' => 'application/json'], '{"error":"Unauthorized"}'),
			]
		);
		$handlerStack = HandlerStack::create($mock);
		$client = new \GuzzleHttp\Client(['handler' => $handlerStack]);
		$httpService = new HttpService($client);

		$output = $this->createMock(\Symfony\Component\Console\Output\OutputInterface::class);
		$output->expects($this->once())
			->method('writeln')
			->with($this->stringContains('Unexpected HTTP status code from Manticore: 401'));

		$result = $httpService->isManticoreRunning('127.0.0.1:9308', $output);
		$this->assertFalse($result);
	}

	/**
	 * Tests isManticoreRunning with HTTP 403 response.
	 */
  	public function testIsManticoreRunningStatus403(): void {
		$mock = new MockHandler(
			[
			new Response(403, ['Content-Type' => 'application/json'], '{"error":"Forbidden"}'),
			]
		);
		$handlerStack = HandlerStack::create($mock);
		$client = new \GuzzleHttp\Client(['handler' => $handlerStack]);
		$httpService = new HttpService($client);

		$output = $this->createMock(\Symfony\Component\Console\Output\OutputInterface::class);
		$output->expects($this->once())
			->method('writeln')
			->with($this->stringContains('Unexpected HTTP status code from Manticore: 403'));

		$result = $httpService->isManticoreRunning('127.0.0.1:9308', $output);
		$this->assertFalse($result);
	}

	/**
	 * Tests isManticoreRunning with HTTP 429 response.
	 */
  	public function testIsManticoreRunningStatus429(): void {
		$mock = new MockHandler(
			[
			new Response(429, ['Content-Type' => 'application/json'], '{"error":"Too many requests"}'),
			]
		);
		$handlerStack = HandlerStack::create($mock);
		$client = new \GuzzleHttp\Client(['handler' => $handlerStack]);
		$httpService = new HttpService($client);

		$output = $this->createMock(\Symfony\Component\Console\Output\OutputInterface::class);
		$output->expects($this->once())
			->method('writeln')
			->with($this->stringContains('Unexpected HTTP status code from Manticore: 429'));

		$result = $httpService->isManticoreRunning('127.0.0.1:9308', $output);
		$this->assertFalse($result);
	}

	/**
	 * Tests isManticoreRunning with a connection failure.
	 */
  	public function testIsManticoreRunningConnectionFailure(): void {
		$mock = new MockHandler(
			[
			new RequestException('Connection refused', new Request('GET', 'http://127.0.0.1:9308/')),
			]
		);
		$handlerStack = HandlerStack::create($mock);
		$client = new \GuzzleHttp\Client(['handler' => $handlerStack]);
		$httpService = new HttpService($client);

		$output = $this->createMock(\Symfony\Component\Console\Output\OutputInterface::class);
		$output->expects($this->once())
			->method('writeln')
			->with($this->stringContains('Failed to connect to Manticore'));

		$result = $httpService->isManticoreRunning('127.0.0.1:9308', $output);
		$this->assertFalse($result);
	}

	/**
	 * Tests isManticoreRunning with an invalid HTTP port.
	 */
  	public function testIsManticoreRunningInvalidPort(): void {
		$mock = new MockHandler(
			[
			new RequestException('Invalid port', new Request('GET', 'http://127.0.0.1:9308/')),
			]
		);
		$handlerStack = HandlerStack::create($mock);
		$client = new \GuzzleHttp\Client(['handler' => $handlerStack]);
		$httpService = new HttpService($client);

		$output = $this->createMock(\Symfony\Component\Console\Output\OutputInterface::class);
		$output->expects($this->once())
			->method('writeln')
			->with($this->stringContains('Failed to connect to Manticore'));

		$result = $httpService->isManticoreRunning('127.0.0.1:9308', $output);
		$this->assertFalse($result);
	}


}

<?php declare(strict_types=1);

namespace Manticore\Service;

use GuzzleHttp\ClientInterface;
use GuzzleHttp\Exception\GuzzleException;
use GuzzleHttp\Exception\RequestException;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Service for checking the status of the Manticore Search instance via HTTP.
 */
class HttpService
{
	private ClientInterface $httpClient;

	/**
	 * Initializes the HTTP service with a Guzzle client.
	 */
	public function __construct(ClientInterface $httpClient) {
		$this->httpClient = $httpClient;
	}

	/**
	 * Checks if the Manticore Search instance is running.
	 *
	 * @param string $httpPort HTTP port (e.g., "127.0.0.1:9308")
	 * @param OutputInterface $output Output interface for error messages
	 *
	 * @return bool True if the instance is running (HTTP 200 or 400), false otherwise
	 * @throws GuzzleException
	 */
  	public function isManticoreRunning(string $httpPort, OutputInterface $output): bool {
		try {
			$response = $this->httpClient->request(
				'GET', "http://{$httpPort}/", [
				'headers' => ['Content-Type' => 'application/json'],
				'http_errors' => false, // Don't throw exceptions for HTTP error status codes
				]
			);
			$statusCode = $response->getStatusCode();
			if (in_array($statusCode, [200, 400], true)) {
				return true;
			}
			$output->writeln("Unexpected HTTP status code from Manticore: {$statusCode}");
			return false;
		} catch (RequestException $e) {
			$output->writeln("Failed to connect to Manticore at http://{$httpPort}: {$e->getMessage()}");
			return false;
		}
	}
}

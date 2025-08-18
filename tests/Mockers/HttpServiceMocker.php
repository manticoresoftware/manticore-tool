<?php declare(strict_types=1);

namespace Manticore\Tests\Mockers;

use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;
use Manticore\Service\HttpService;

/**
 * Simple HTTP service mocker for testing.
 */
class HttpServiceMocker
{
    /**
     * Creates a mock HttpService with specified response status.
     */
    public static function create(int $status = 200, string $body = '{"status":"ok"}'): HttpService
    {
        $mock = new MockHandler([
            $status >= 400
                ? new \GuzzleHttp\Exception\RequestException('Connection refused', new Request('GET', 'http://127.0.0.1:9308/'))
                : new Response($status, ['Content-Type' => 'application/json'], $body),
            new Response(200, ['Content-Type' => 'application/json'], '{"status":"ok"}'),
            new Response(200, ['Content-Type' => 'application/json'], '{"status":"ok"}'),
            new Response(200, ['Content-Type' => 'application/json'], '{"status":"ok"}'),
            new Response(200, ['Content-Type' => 'application/json'], '{"status":"ok"}'),
            new Response(200, ['Content-Type' => 'application/json'], '{"status":"ok"}'),
        ]);

        $handlerStack = HandlerStack::create($mock);
        $client = new \GuzzleHttp\Client(['handler' => $handlerStack]);

        return new HttpService($client);
    }
}



<?php declare(strict_types=1);

namespace Manticore;

use GuzzleHttp\Client;
use Manticore\Command\ManticoreCommand;
use Manticore\Service\AuthService;
use Manticore\Service\HttpService;
use Symfony\Component\Console\Application;

/**
 * Entry point for the Manticore Search Management Tool CLI.
 * Initializes and runs the Symfony Console application with the ManticoreCommand.
 */
require_once __DIR__.'/../vendor/autoload.php';

$application = new Application();
$application->add(
	new ManticoreCommand(
		new HttpService(new Client(['timeout' => 2.0])),
		new AuthService()
	)
);
$application->run();

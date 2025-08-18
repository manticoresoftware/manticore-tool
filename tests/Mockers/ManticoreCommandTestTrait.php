<?php declare(strict_types=1);

namespace Manticore\Tests\Mockers;

use Manticore\Command\ManticoreCommand;
use Manticore\Service\AuthService;
use Symfony\Component\Console\Application;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * Trait for common ManticoreCommand test setup.
 * Provides methods to create and configure ManticoreCommand instances for testing.
 */
trait ManticoreCommandTestTrait
{
    protected Application $application;
    protected CommandTester $commandTester;

    /**
     * Sets up a ManticoreCommand with real AuthService and mocked HttpService.
     */
    protected function setupManticoreCommand(): void
    {
        $this->application = new Application();
        $httpService = HttpServiceMocker::create();
        $authService = new AuthService();
        $command = new ManticoreCommand($httpService, $authService);
        $this->application->add($command);
        $this->commandTester = new CommandTester($this->application->find('manticore'));
    }

    /**
     * Sets up a ManticoreCommand with custom AuthService and HttpService.
     */
    protected function setupManticoreCommandWithServices($httpService, $authService): void
    {
        $this->application = new Application();
        $command = new ManticoreCommand($httpService, $authService);
        $this->application->add($command);
        $this->commandTester = new CommandTester($this->application->find('manticore'));
    }

    /**
     * Sets up a ManticoreCommand with custom HttpService and real AuthService.
     */
    protected function setupManticoreCommandWithHttpService($httpService): void
    {
        $this->setupManticoreCommandWithServices($httpService, new AuthService());
    }

    /**
     * Creates a temporary auth file and config for testing.
     */
    protected function createTempAuthSetup(string $tempDir): array
    {
        $authPath = $tempDir . '/auth.json';
        $configPath = $tempDir . '/manticore.conf';

        // Create empty auth file
        file_put_contents($authPath, json_encode(['users' => [], 'permissions' => []]));
        chmod($authPath, 0600);

        // Create config file
        $configContent = <<<EOT
searchd {
    listen = 127.0.0.1:9308:http
    auth = {$authPath}
}
EOT;
        file_put_contents($configPath, $configContent);

        return ['authPath' => $authPath, 'configPath' => $configPath];
    }
}
<?php

namespace Manticore\Tests\Mockers;

use Manticore\Service\AuthService;
use PHPUnit\Framework\TestCase;

/**
 * Simple auth service mocker for testing.
 */
class AuthServiceMocker extends TestCase
{
    private array $errorScenarios = [];

    /**
     * Creates a basic mock AuthService for testing.
     */
    public function create(): AuthService
    {
        $authService = $this->createMock(AuthService::class);

        $authService->method('initializePaths')->willReturnSelf();
        $authService->method('getHttpPort')->willReturn('127.0.0.1:9308');
        $authService->method('isAuthEnabled')->willReturn(true);
        $authService->method('acquireLock')->willReturn(true);
        $authService->method('readAuthData')->willReturn(['users' => [], 'permissions' => []]);

        // Configure methods based on error scenarios
        $this->configureMethod($authService, 'addUser', function($username, $password, $output) {
            if (empty($username)) {
                $output->writeln('ERROR: Username is required.');
                return 1;
            }
            if (empty($password)) {
                $output->writeln("ERROR: Password cannot be empty.");
                return 1;
            }
            return 0;
        });

        $this->configureMethod($authService, 'deleteUser', function($username, $output) {
            if (empty($username)) {
                $output->writeln('ERROR: Username is required.');
                return 1;
            }
            return 0;
        });

        $this->configureMethod($authService, 'updatePassword', function($username, $password, $output) {
            if (empty($username)) {
                $output->writeln('ERROR: Username is required.');
                return 1;
            }
            return 0;
        });

        $this->configureMethod($authService, 'generateUserToken', function($username, $output) {
            if (empty($username)) {
                $output->writeln('ERROR: Username is required.');
                return ['status' => 1, 'token' => ''];
            }
            return ['status' => 0, 'token' => 'test_token'];
        });

        $this->configureMethod($authService, 'addPermission', function($username, $action, $target, $allow, $budget, $output) {
            if (!$username || !$action || !$target) {
                $output->writeln('ERROR: Missing required arguments: --user, --action, --target, --allow');
                return 1;
            }
            return 0;
        });

        $this->configureMethod($authService, 'deletePermission', function($username, $action, $target, $output) {
            if (!$username || !$action || !$target) {
                $output->writeln('ERROR: Missing required arguments: --user, --action, --target');
                return 1;
            }
            return 0;
        });

        return $authService;
    }

    /**
     * Configures a method on the mock with error handling.
     */
    private function configureMethod($mock, string $methodName, callable $callback): void
    {
        if (isset($this->errorScenarios[$methodName])) {
            $mock->method($methodName)->willReturnCallback($this->errorScenarios[$methodName]);
        } else {
            $mock->method($methodName)->willReturnCallback($callback);
        }
    }

    /**
     * Creates a mock AuthService that simulates specific error conditions.
     */
    public function createWithErrors(array $errorScenarios = []): \Manticore\Service\AuthService
    {
        $this->errorScenarios = $errorScenarios;
        return $this->create();
    }
}
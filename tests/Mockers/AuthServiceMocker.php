<?php declare(strict_types=1);

namespace Manticore\Tests\Mockers;

use Manticore\Service\AuthService;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

/**
 * Simple auth service mocker for testing.
 */
class AuthServiceMocker extends TestCase
{
	/** @var array<string, callable> */
	private array $errorScenarios = [];

	/**
	 * Creates a basic mock AuthService for testing.
	 */
	public function create(): AuthService {
		$authService = $this->createMock(AuthService::class);

		$this->configureBasicMethods($authService);
		$this->configureUserMethods($authService);
		$this->configurePermissionMethods($authService);

		return $authService;
	}

	/**
	 * Configure basic service methods.
	 */
	private function configureBasicMethods(MockObject $authService): void {
		$authService->method('initializePaths')->willReturnSelf();
		$authService->method('getHttpPort')->willReturn('127.0.0.1:9308');
		$authService->method('isAuthEnabled')->willReturn(true);
		$authService->method('acquireLock')->willReturn(true);
		$authService->method('readAuthData')->willReturn(['users' => [], 'permissions' => []]);
	}

	/**
	 * Configure user-related methods.
	 */
	private function configureUserMethods(MockObject $authService): void {
		$this->configureAddUserMethod($authService);
		$this->configureDeleteUserMethod($authService);
		$this->configureUpdatePasswordMethod($authService);
		$this->configureGenerateTokenMethod($authService);
	}

	/**
	 * Configure permission-related methods.
	 */
	private function configurePermissionMethods(MockObject $authService): void {
		$this->configureAddPermissionMethod($authService);
		$this->configureDeletePermissionMethod($authService);
	}

	/**
	 * Configure addUser method.
	 */
	private function configureAddUserMethod(MockObject $authService): void {
		$this->configureMethod(
			$authService, 'addUser',
			$this->createValidationCallback(
				'ERROR: Username is required.',
				'ERROR: Password cannot be empty.'
			)
		);
	}

	/**
	 * Configure deleteUser method.
	 */
	private function configureDeleteUserMethod(MockObject $authService): void {
		$this->configureMethod(
			$authService, 'deleteUser',
			$this->createSimpleValidationCallback(
				fn($username) => empty($username),
				'ERROR: Username is required.'
			)
		);
	}

	/**
	 * Configure updatePassword method.
	 */
	private function configureUpdatePasswordMethod(MockObject $authService): void {
		$this->configureMethod(
			$authService, 'updatePassword',
			function ($username, $password, $output) {
				unset($password);
				if (empty($username)) {
					$output->writeln('ERROR: Username is required.');
					return 1;
				}
				return 0;
			}
		);
	}

	/**
	 * Configure generateUserToken method.
	 */
	private function configureGenerateTokenMethod(MockObject $authService): void {
		$this->configureMethod(
			$authService, 'generateUserToken',
			function ($username, $output) {
				if (empty($username)) {
					$output->writeln('ERROR: Username is required.');
					return ['status' => 1, 'token' => ''];
				}
				return ['status' => 0, 'token' => 'test_token'];
			}
		);
	}

	/**
	 * Configure addPermission method.
	 */
	private function configureAddPermissionMethod(MockObject $authService): void {
		$this->configureMethod(
			$authService, 'addPermission',
			function ($username, $action, $target, $allow, $budget, $output) {
				if (!$username || !$action || !$target) {
					$output->writeln('ERROR: Missing required arguments: --user, --action, --target, --allow');
					return 1;
				}
				unset($allow, $budget);
				return 0;
			}
		);
	}

	/**
	 * Configure deletePermission method.
	 */
	private function configureDeletePermissionMethod(MockObject $authService): void {
		$this->configureMethod(
			$authService, 'deletePermission',
			function ($username, $action, $target, $output) {
				if (!$username || !$action || !$target) {
					$output->writeln('ERROR: Missing required arguments: --user, --action, --target');
					return 1;
				}
				return 0;
			}
		);
	}

	/**
	 * Create a validation callback for methods with username and password.
	 */
	private function createValidationCallback(
		string $usernameError,
		string $passwordError
	): callable {
		return function ($username, $password, $output) use ($usernameError, $passwordError) {
			if (empty($username)) {
				$output->writeln($usernameError);
				return 1;
			}
			if (empty($password)) {
				$output->writeln($passwordError);
				return 1;
			}
			return 0;
		};
	}

	/**
	 * Create a simple validation callback for methods with single parameter.
	 */
	private function createSimpleValidationCallback(callable $validator, string $errorMessage): callable {
		return function ($param, $output) use ($validator, $errorMessage) {
			if ($validator($param)) {
				$output->writeln($errorMessage);
				return 1;
			}
			return 0;
		};
	}

	/**
	 * Configures a method on the mock with error handling.
	 */
	/**
	 * Configures a method on the mock with error handling.
	 * @param MockObject $mock
	 * @param string $methodName
	 * @param callable $callback
	 */
	private function configureMethod($mock, string $methodName, callable $callback): void {
		if (isset($this->errorScenarios[$methodName])) {
			$mock->method($methodName)->willReturnCallback($this->errorScenarios[$methodName]);
		} else {
			$mock->method($methodName)->willReturnCallback($callback);
		}
	}

	/**
	 * Creates a mock AuthService that simulates specific error conditions.
	 */
	/**
	 * Creates a mock AuthService that simulates specific error conditions.
	 * @param array<string, callable> $errorScenarios
	 */
	public function createWithErrors(array $errorScenarios = []): AuthService {
		$this->errorScenarios = $errorScenarios;
		return $this->create();
	}
}

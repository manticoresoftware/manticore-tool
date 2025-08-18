<?php declare(strict_types=1);

namespace Manticore\Command;

use Manticore\Service\AuthService;
use Manticore\Service\HttpService;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Question\Question;

/**
  * Manticore Search Management Tool CLI command.
  * Handles user and permission management commands, delegating to AuthService and HttpService.
  */
final class ManticoreCommand extends Command
{
	protected static $defaultName = 'manticore';
	private AuthService $authService;
	private HttpService $httpService;

	/**
	 * Initializes the command with required services.
	 */
	public function __construct(
		HttpService $httpService,
		AuthService $authService
	) {
		parent::__construct();
		$this->authService = $authService;
		$this->httpService = $httpService;
	}

	/**
	 * Configures the command with options and arguments.
	 */
	protected function configure(): void {
		$this
			->setDescription('Manticore Search Management Tool')
			->addOption('config', 'c', InputOption::VALUE_REQUIRED, 'Path to Manticore Search configuration file')
			->addArgument('operation', InputArgument::REQUIRED, 'Operation to execute (e.g., user add, permission list)')
			->addArgument('arguments', InputArgument::IS_ARRAY, 'Arguments for the operation');
	}

	/**
	 * Executes the specified command, handling user and permission operations.
	 * Checks if Manticore is running and authentication is enabled, logging actions and errors.
	 * @param InputInterface $input User input containing command and arguments
	 * @param OutputInterface $output Output interface for displaying messages
	 * @return int Command status (0 for success, 1 for failure)
	 */
	protected function execute(InputInterface $input, OutputInterface $output): int {
		$this->authService->initializePaths((string)$input->getOption('config'), $output);
		$commandParts = explode(' ', (string)$input->getArgument('operation'));
		$mainCommand = $commandParts[0] ?? '';
		$subCommand = $commandParts[1] ?? '';

		if ($mainCommand === '' || in_array($mainCommand, ['-h', '--help'], true)) {
			$this->showHelp($output);
			return Command::SUCCESS;
		}

		if (!$this->httpService->isManticoreRunning($this->authService->getHttpPort(), $output)) {
			$output->writeln(
				'ERROR: The Manticore Search instance is not running. '.
				'Please start the instance and try again.'
			);
			return Command::FAILURE;
		}

		$lockHandle = $this->authService->acquireLock($output);
		if ($lockHandle === false) {
			return Command::FAILURE;
		}

		$result = Command::FAILURE;
		try {
			switch ("{$mainCommand} {$subCommand}") {
				case 'user add':
					$result = $this->addUser($input, $output);
					break;
				case 'user token':
					$result = $this->generateToken($input, $output);
					break;
				case 'user password':
					$result = $this->updatePassword($input, $output);
					break;
				case 'user delete':
					$result = $this->deleteUser($input, $output);
					break;
				case 'user list':
					$result = $this->listUsers($output);
					break;
				case 'permission add':
					$result = $this->addPermission($input, $output);
					break;
				case 'permission delete':
					$result = $this->deletePermission($input, $output);
					break;
				case 'permission list':
					$result = $this->listPermissions($output);
					break;
				default:
					$output->writeln("ERROR: Unknown command '{$mainCommand} {$subCommand}'");
					$this->showHelp($output);
					$result = Command::FAILURE;
			}
		} finally {
			$this->authService->releaseLock($lockHandle);
		}

		if (!$this->authService->isAuthEnabled()
			&& !in_array($mainCommand, ['-h', '--help'], true)
			&& $result !== Command::FAILURE) {
			$output->writeln(
				'NOTICE: Authentication is not enabled in the Manticore Search configuration (auth = true is missing).'
			);
		}

		return $result;
	}

	/**
	 * Adds a new user with the specified username and password.
	 * Prompts for a password interactively or accepts it via a pipe.
	 * @param InputInterface $input User input containing username
	 * @param OutputInterface $output Output interface for displaying messages
	 * @return int Command status (0 for success, 1 for failure)
	 */
	private function addUser(InputInterface $input, OutputInterface $output): int {
		$args = $input->getArgument('arguments');
		if (empty($args)) {
			$output->writeln('ERROR: Username is required.');
			return Command::FAILURE;
		}
		$username = $args[0];

		$password = $this->readPassword($input, $output, 'Enter password: ');

		if ($password === '') {
			$output->writeln('ERROR: Password cannot be empty.');
			return Command::FAILURE;
		}

		$result = $this->authService->addUser($username, $password, $output);
		if ($result !== Command::SUCCESS) {
             $output->writeln("Failed to add user '{$username}': User already exists");
		} else {
             $output->writeln("Added user '{$username}'");
		}
		return $result;
	}

	/**
	 * Generates or updates a token for the specified user.
	 * @param InputInterface $input User input containing username
	 * @param OutputInterface $output Output interface for displaying the generated token
	 * @return int Command status (0 for success, 1 for failure)
	 */
	private function generateToken(InputInterface $input, OutputInterface $output): int {
		$args = $input->getArgument('arguments');
		if (empty($args)) {
			$output->writeln('ERROR: Username is required.');
			return Command::FAILURE;
		}
		$username = $args[0];

		$result = $this->authService->generateUserToken($username, $output);
		if ($result['status'] === Command::SUCCESS) {
			$output->writeln("Generated token for '{$username}': {$result['token']}");
		}
		return $result['status'];
	}

	/**
	 * Updates the password for an existing user.
	 * Prompts for a new password interactively or accepts it via a pipe.
	 * @param InputInterface $input User input containing username
	 * @param OutputInterface $output Output interface for displaying messages
	 * @return int Command status (0 for success, 1 for failure)
	 */
	private function updatePassword(InputInterface $input, OutputInterface $output): int {
		$args = $input->getArgument('arguments');
		if (empty($args)) {
			$output->writeln('ERROR: Username is required.');
			return Command::FAILURE;
		}
		$username = $args[0];

		$password = $this->readPassword($input, $output, 'Enter new password: ');

		if ($password === '') {
			$output->writeln('ERROR: Password cannot be empty.');
			return Command::FAILURE;
		}

		$result = $this->authService->updatePassword($username, $password, $output);
		return $result;
	}

	/**
	 * Deletes an existing user and their associated permissions.
	 * @param InputInterface $input User input containing username
	 * @param OutputInterface $output Output interface for displaying messages
	 * @return int Command status (0 for success, 1 for failure)
	 */
	private function deleteUser(InputInterface $input, OutputInterface $output): int {
		$args = $input->getArgument('arguments');
		if (empty($args)) {
			$output->writeln('ERROR: Username is required.');
			return Command::FAILURE;
		}
		$username = $args[0];

		$result = $this->authService->deleteUser($username, $output);
		return $result;
	}

	/**
	 * Lists all users stored in the authentication data.
	 * @param OutputInterface $output Output interface for displaying user list
	 * @return int Command status (0 for success)
	 */
	private function listUsers(OutputInterface $output): int {
		$data = $this->authService->readAuthData($output);
		$output->writeln('+-------------+');
		$output->writeln('| username    |');
		$output->writeln('+-------------+');
		foreach ($data['users'] as $user) {
			$output->writeln(sprintf('| %-11s |', $user['username']));
		}
		$output->writeln('+-------------+');
		return Command::SUCCESS;
	}

	/**
	 * Adds a permission for a user with specified action, target, and allow status.
	 * @param InputInterface $input User input containing permission arguments
	 * @param OutputInterface $output Output interface for displaying messages
	 * @return int Command status (0 for success, 1 for failure)
	 */
	private function addPermission(InputInterface $input, OutputInterface $output): int {
		$args = $input->getArgument('arguments');
		$options = [
			'user' => null,
			'action' => null,
			'target' => null,
			'allow' => null,
			'budget' => null,
		];

		for ($i = 0; $i < sizeof($args); $i += 2) {
			$key = str_replace('--', '', $args[$i]);
			if (!isset($args[$i + 1])) {
				continue;
			}

			$options[$key] = $args[$i + 1];
		}

		if (in_array(null, [$options['user'], $options['action'], $options['target'], $options['allow']], true)) {
			$output->writeln('ERROR: Missing required arguments: --user, --action, --target, --allow');
			return Command::FAILURE;
		}

		$allow = filter_var($options['allow'], FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);
		if ($allow === null) {
			$output->writeln('ERROR: --allow must be true or false.');
			return Command::FAILURE;
		}

		$result = $this->authService->addPermission(
			$options['user'],
			$options['action'],
			$options['target'],
			$allow,
			$options['budget'],
			$output
		);
		return $result;
	}

	/**
	 * Deletes a specific permission for a user.
	 * @param InputInterface $input User input containing permission arguments
	 * @param OutputInterface $output Output interface for displaying messages
	 * @return int Command status (0 for success, 1 for failure)
	 */
	private function deletePermission(InputInterface $input, OutputInterface $output): int {
		$args = $input->getArgument('arguments');
		$options = [
			'user' => null,
			'action' => null,
			'target' => null,
		];

		for ($i = 0; $i < sizeof($args); $i += 2) {
			$key = str_replace('--', '', $args[$i]);
			if (!isset($args[$i + 1])) {
				continue;
			}

			$options[$key] = $args[$i + 1];
		}

		if (in_array(null, [$options['user'], $options['action'], $options['target']], true)) {
			$output->writeln('ERROR: Missing required arguments: --user, --action, --target');
			return Command::FAILURE;
		}

		$result = $this->authService->deletePermission(
			$options['user'], $options['action'], $options['target'], $output
		);
		return $result;
	}

	/**
	 * Lists all permissions stored in the authentication data.
	 * @param OutputInterface $output Output interface for displaying permission list
	 * @return int Command status (0 for success)
	 */
	private function listPermissions(OutputInterface $output): int {
		$data = $this->authService->readAuthData($output);
		$output->writeln('+-------------+--------+---------------+-------+--------------------------+');
		$output->writeln('| username    | action | target        | allow | budget                   |');
		$output->writeln('+-------------+--------+---------------+-------+--------------------------+');
		foreach ($data['permissions'] as $perm) {
			$budget = isset($perm['budget']) ? json_encode($perm['budget']) : 'null';
			$output->writeln(
				sprintf(
					'| %-11s | %-6s | %-13s | %-5s | %-24s |',
					$perm['username'], $perm['action'], $perm['target'], $perm['allow'] ? 'true' : 'false', $budget
				)
			);
		}
		$output->writeln('+-------------+--------+---------------+-------+--------------------------+');
		return Command::SUCCESS;
	}

	/**
	 * Displays the help message for the CLI tool.
	 * @param OutputInterface $output Output interface for displaying help text
	 */
	private function showHelp(OutputInterface $output): void {
		$output->writeln(
			<<<EOT
Manticore Search Management Tool

Usage:
  manticore [options] <command>

Commands:
  user add <username>             Add a new user. Prompts for a password interactively or accepts it via a pipe.
  user token <username>           Generates or updates a user's token for HTTP authentication.
  user password <username>        Update an existing user's password.
  user delete <username>          Delete an existing user.
  user list                       List all users.

  permission add --user <username> --action <action> --target <target> --allow <true|false> [--budget <budget>]
                                  Add permissions for a user. Specify action (read, write, schema, admin, replication),
                                  target (e.g., "table/<table name>" or "*"), allow (true/false), 
                                  and an optional budget.
  permission delete --user <username> --action <action> --target <target>
                                  Remove specific permission for a user.
  permission list                 List all permissions.

Options:
  -c, --config <path>             Specify the path to the Manticore Search configuration file.
                                  If not provided, the tool uses default locations 
                                  (e.g., /etc/manticoresearch/manticore.conf).
  -h, --help                      Show this usage information.

Examples:
  # Add a new user interactively
  manticore user add admin
  # The tool prompts for a password:
  # "Enter password:"

  # Add a new user with a password provided via a pipe
  echo "mypassword" | manticore user add admin

  # Delete a user
  manticore user delete admin

  # List all users
  manticore user list

  # Creates or updates the token of user "admin"
  manticore user token admin

  # Add permissions for a user
  manticore permission add --user admin --action read --target "*" --allow true \
    --budget '{"queries_per_minute":1000}'

  # Remove permissions for a user for a specific table
  manticore permission delete --user admin --action read --target "table/mytable"

  # List all users and their permissions
  manticore permission list
EOT
		);
	}

	/**
	 * Reads password from user input with support for both interactive and non-interactive modes.
	 * @param InputInterface $input User input
	 * @param OutputInterface $output Output interface
	 * @param string $prompt Prompt message
	 * @return string Password
	 */
	private function readPassword(InputInterface $input, OutputInterface $output, string $prompt): string {
		// Try reading from input stream first (works with CommandTester)
		if ($input->isInteractive()) {
			$helper = $this->getHelper('question');
			$question = new Question($prompt);
			$question->setHidden(true);

			try {
				$password = $helper->ask($input, $output, $question);
				if ($password !== null && $password !== '') {
					return $password;
				}
			} catch (\Exception $e) {
				// Interactive input failed, try stream
			}
		}

		// Try reading from input stream
		$stream = $input->getStream();
		if ($stream) {
            $read = fgets($stream, 4096);
            if ($read !== false) {
                $password = trim($read);
                if (!empty($password)) {
                    return $password;
                }
            }
		}

		// Try reading from STDIN
		$stdin = fopen('php://stdin', 'r');
		if ($stdin) {
			stream_set_blocking($stdin, false);
			$input = fgets($stdin, 4096);
			fclose($stdin);

			if ($input !== false) {
				$password = trim($input);
				if (!empty($password)) {
					return $password;
				}
			}
		}

		// If no password available, return empty string (will be validated later)
		return '';
	}
}

<?php

declare(strict_types=1);

namespace Kneppetelt\Cli\Commands;

use chillerlan\QRCode\Common\EccLevel;
use chillerlan\QRCode\QRCode;
use chillerlan\QRCode\QROptions;
use Kneppetelt\Audit\Actor;
use Kneppetelt\Auth\MfaService;
use Kneppetelt\Auth\Passwords;
use Kneppetelt\Auth\Totp;
use Kneppetelt\Cli\Acting;
use Kneppetelt\Cli\Command;
use Kneppetelt\Cli\Input;
use Kneppetelt\Cli\Output;
use Kneppetelt\Core\App;
use Kneppetelt\Core\UserError;
use Kneppetelt\Users\User;
use Kneppetelt\Users\UserRepository;
use Kneppetelt\Users\UserService;

/** `user:*` commands: manage users from the server shell. Audited as actor "cli". */
final class UserCommand implements Command
{
    /** @param \Closure(): App $app */
    public function __construct(private readonly \Closure $app)
    {
    }

    public function name(): string
    {
        return 'user';
    }

    public function description(): string
    {
        return 'Manage users: user:create, user:list, user:disable, user:enable, user:unlock, user:password, user:reset-mfa, user:invite';
    }

    public function usage(): string
    {
        return <<<'TXT'
            Usage:
              php bin/kneppetelt user:create --email=EMAIL --name="NAME" [--type=admin|staff]
                                             [--invite | --password] [--totp] [--break-glass]
              php bin/kneppetelt user:list [--type=admin|staff|guest] [--json]
              php bin/kneppetelt user:disable EMAIL
              php bin/kneppetelt user:enable EMAIL
              php bin/kneppetelt user:unlock EMAIL
              php bin/kneppetelt user:password EMAIL      Set a new password (asked for)
              php bin/kneppetelt user:reset-mfa EMAIL     Remove authenticator app and recovery codes
              php bin/kneppetelt user:invite EMAIL        Send the invitation email again
              php bin/kneppetelt user:update EMAIL [--name="NAME"] [--type=admin|staff]

            user:create options:
              --type=TYPE     admin or staff (default: staff)
              --invite        Email an invitation link instead of setting a password here
              --password      Set the password here (asked for, twice). Default when
                              --invite is not given.
              --totp          Set up an authenticator app now, by scanning a QR code
                              shown in the terminal
              --break-glass   Emergency admin account: may still use local sign-in
                              after Entra ID is enforced. Needs a 20+ character
                              password and an authenticator app (implies --totp).
            TXT;
    }

    public function run(Input $input, Output $output): int
    {
        $action = (string) $input->argument(0, '');
        $app = ($this->app)();
        $users = $app->services->get(UserRepository::class);
        $service = $app->services->get(UserService::class);
        $acting = Acting::resolve($input, $app);
        $acting->requireAdmin();
        if ($action !== 'list') {
            $acting->requireWrite();
        }
        if ($acting->user !== null && in_array($action, ['create', 'password'], true)) {
            // Passwords (and break-glass accounts) are set only by someone at the server.
            throw new UserError('cli.error.local_only');
        }
        $actor = $acting->actor;

        if ($action === 'create') {
            return $this->create($input, $output, $app);
        }
        if ($action === 'list') {
            return $this->list($input, $output, $users);
        }

        $email = (string) $input->argument(1, '');
        $user = $users->findByEmail($email);
        if ($action === '' || !in_array($action, ['disable', 'enable', 'unlock', 'password', 'reset-mfa', 'invite', 'update'], true)) {
            $output->error($this->usage());

            return 2;
        }
        if ($user === null) {
            $output->error("No user with email address '{$email}'.");

            return 1;
        }

        switch ($action) {
            case 'disable':
                $service->setDisabled($user, true, $actor);
                $output->success("{$user->email} is disabled and signed out.");
                break;
            case 'enable':
                $service->setDisabled($user, false, $actor);
                $output->success("{$user->email} is enabled.");
                break;
            case 'unlock':
                $service->unlock($user, $actor);
                $output->success("{$user->email} is unlocked.");
                break;
            case 'password':
                $password = $this->askPassword($output, $user->email, $user->breakGlass, $service);
                if ($password === null) {
                    return 1;
                }
                $service->setPassword($user, $password, $actor);
                $output->success("Password set for {$user->email}. Their other sessions were signed out.");
                break;
            case 'reset-mfa':
                $app->services->get(MfaService::class)->reset($user, $actor);
                $output->success("Sign-in codes reset for {$user->email}. They have been told by email.");
                break;
            case 'invite':
                $service->sendInvite($user, $actor);
                $output->success("Invitation queued for {$user->email}.");
                break;
            case 'update':
                // Admin rights are only ever given by hand: here or on the admin page.
                $name = (string) ($input->option('name') ?? $user->displayName);
                $service->update($user, $name, (string) ($input->option('type') ?? $user->type), $actor);
                $output->success("{$user->email} updated.");
                break;
        }

        return 0;
    }

    private function create(Input $input, Output $output, App $app): int
    {
        $breakGlass = $input->flag('break-glass');
        $type = $breakGlass ? 'admin' : ($input->option('type') ?? 'staff');
        $email = $input->option('email') ?? $output->ask('Email address');
        $name = $input->option('name') ?? $output->ask('Name');
        $service = $app->services->get(UserService::class);

        if ($breakGlass && $input->flag('invite')) {
            $output->error('Emergency (break-glass) accounts must be set up here, not by invitation.');

            return 2;
        }

        $password = null;
        if (!$input->flag('invite')) {
            if (!$output->isInteractive()) {
                $output->error('A password must be typed in an interactive terminal. Use --invite to email an invitation instead.');

                return 2;
            }
            $password = $this->askPassword($output, (string) $email, $breakGlass, $service);
            if ($password === null) {
                return 1;
            }
        }

        $user = $service->create((string) $email, (string) $name, $type, Actor::cli(), $password, $breakGlass);
        $output->success("Created {$type} {$user->email}" . ($password === null ? ' and queued an invitation email.' : '.'));

        if ($password !== null && ($breakGlass || $input->flag('totp'))) {
            return $this->enrollTotp($user, $output, $app) ? 0 : 1;
        }

        return 0;
    }

    private function list(Input $input, Output $output, UserRepository $users): int
    {
        $result = $users->search(['type' => (string) $input->option('type', '')], 1000);
        if ($input->flag('json')) {
            $output->json(array_map(static fn (User $u): array => [
                'uuid' => $u->uuid, 'email' => $u->email, 'name' => $u->displayName, 'type' => $u->type,
                'status' => $u->status, 'locked' => $u->isLocked(), 'break_glass' => $u->breakGlass, 'last_login_at' => $u->lastLoginAt,
            ], $result['users']));

            return 0;
        }

        foreach ($result['users'] as $u) {
            $output->line(sprintf(
                '%-40s %-6s %-9s %s%s',
                $u->email,
                $u->type,
                $u->status,
                $u->isLocked() ? 'LOCKED ' : '',
                $u->breakGlass ? 'BREAK-GLASS' : '',
            ));
        }
        $output->line("{$result['total']} user(s).");

        return 0;
    }

    private function askPassword(Output $output, string $email, bool $breakGlass, UserService $service): ?string
    {
        $suggestion = Passwords::generate($breakGlass ? 28 : 20);
        $output->line('Type a password, or press Enter to use this generated one: ' . $suggestion);
        $password = $output->ask('Password', '', true);
        if ($password === '') {
            $password = $suggestion;
            $output->warn('Using the generated password shown above. Store it in a password manager now.');
        } elseif ($output->ask('Repeat the password', '', true) !== $password) {
            $output->error('The passwords do not match.');

            return null;
        }

        // Throws UserError (shown by Application) if the policy refuses it.
        $service->checkPassword($password, $email, $breakGlass);

        return $password;
    }

    private function enrollTotp(User $user, Output $output, App $app): bool
    {
        $issuer = (string) $app->settings->get('branding.product_name', 'Kneppetelt');
        $secret = Totp::generateSecret();
        $uri = Totp::uri($issuer, $user->email, $secret);

        $output->line();
        $output->info('Set up the authenticator app: scan this QR code');
        $output->line(self::terminalQr($uri));
        $output->line('Cannot scan? Enter this key in the app: ' . trim(chunk_split($secret, 4, ' ')));

        for ($attempt = 1; $attempt <= 3; $attempt++) {
            $code = $output->ask('Enter the 6-digit code the app shows');
            $codes = $app->services->get(MfaService::class)->confirmTotp($user, $secret, $code, Actor::cli());
            if ($codes !== null) {
                $output->success('Authenticator app confirmed.');
                $output->line();
                $output->warn('Recovery codes: store them safely (e.g. a password manager). They are shown only now:');
                foreach ($codes as $recovery) {
                    $output->line('  ' . $recovery);
                }

                return true;
            }
            $output->error('That code is not correct. Check the phone\'s clock and try again.');
        }

        $output->error('Authenticator app NOT set up. Run `user:reset-mfa` and sign in on the web to set it up from the account page.');

        return false;
    }

    /**
     * Draws a QR code with half-block characters, two rows per line. Light
     * modules are drawn as blocks, which suits terminals with a dark background.
     */
    private static function terminalQr(string $data): string
    {
        $options = new QROptions(['eccLevel' => EccLevel::L, 'addQuietzone' => true, 'quietzoneSize' => 2]);
        $matrix = (new QRCode($options))->addByteSegment($data)->getQRMatrix()->getMatrix(true);

        $lines = [];
        for ($y = 0, $rows = count($matrix); $y < $rows; $y += 2) {
            $line = '';
            foreach ($matrix[$y] as $x => $dark) {
                $topLight = !$dark;
                $bottomLight = isset($matrix[$y + 1]) ? !$matrix[$y + 1][$x] : true;
                $line .= match (true) {
                    $topLight && $bottomLight => '█',
                    $topLight => '▀',
                    $bottomLight => '▄',
                    default => ' ',
                };
            }
            $lines[] = '  ' . $line;
        }

        return implode(PHP_EOL, $lines);
    }
}

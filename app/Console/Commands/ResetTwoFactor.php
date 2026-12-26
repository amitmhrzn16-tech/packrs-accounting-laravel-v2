<?php

namespace App\Console\Commands;

use App\Models\User;
use App\Services\TwoFactorService;
use Illuminate\Console\Command;

/**
 * The way back in for the last super admin, who has nobody above them to press
 * the button in User Management. Run on the server, by whoever can reach it.
 */
class ResetTwoFactor extends Command
{
    protected $signature = 'two-factor:reset {email : The e-mail they sign in with}';

    protected $description = 'Turn off two-factor for someone who lost their phone and backup codes';

    public function handle(TwoFactorService $twoFactor): int
    {
        $user = User::where('email', strtolower(trim((string) $this->argument('email'))))->first();

        if (! $user) {
            $this->error('Nobody signs in with that e-mail.');

            return self::FAILURE;
        }

        if (! $user->hasTwoFactorEnabled()) {
            $this->info("Two-factor is already off for {$user->email}.");

            return self::SUCCESS;
        }

        if (! $this->confirm("Turn off two-factor for {$user->name} ({$user->email}) and sign them out everywhere?")) {
            return self::FAILURE;
        }

        $twoFactor->resetFor($user);
        $this->info('Done. They sign in with their password alone until they set it up again.');

        return self::SUCCESS;
    }
}

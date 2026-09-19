<?php

namespace App\Services;

use App\Models\Company;
use App\Support\OutboundUrl;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

class SlackNotifier
{
    public const CHANNEL_ADVANCES = 'advances';

    public const CHANNEL_GENERAL = 'general';

    public const MODULE_TRANSACTIONS = 'transactions';

    public const MODULE_ADVANCES = 'advances';

    public const MODULE_SALARIES = 'salaries';

    public const MODULE_CONTRA = 'contra';

    public const MODULE_INTERCOMPANY = 'intercompany';

    public const MODULE_DAILY_CASH = 'daily_cash';

    public const MODULE_COD_CASHOUT = 'cod_cashout';

    public const MODULES = [
        self::MODULE_TRANSACTIONS => 'Transactions (income/expense)',
        self::MODULE_ADVANCES => 'Advance payments',
        self::MODULE_SALARIES => 'Salary payments',
        self::MODULE_CONTRA => 'Contra entries',
        self::MODULE_INTERCOMPANY => 'Intercompany transfers',
        self::MODULE_DAILY_CASH => 'Daily cash',
        self::MODULE_COD_CASHOUT => 'COD cashouts',
    ];

    /**
     * Send a Slack message for a specific company + module. Honors the
     * company-level webhook URL and the per-module toggle stored on
     * companies.slack_modules. If the company is missing, the URL is
     * empty, or the module is disabled, this is a silent no-op.
     */
    public function notifyCompany(?Company $company, string $module, string $title, array $fields = [], ?string $color = null): void
    {
        if (! $company) {
            return;
        }

        $url = trim((string) $company->slack_webhook_url);
        if ($url === '') {
            return;
        }

        if (! self::moduleEnabled($company, $module)) {
            return;
        }

        $this->postWebhook($url, $title, $fields, $color ?? '#3b82f6', $module);
    }

    /**
     * Convenience wrapper that loads the company by id then dispatches.
     */
    public function notifyForCompanyId(?string $companyId, string $module, string $title, array $fields = [], ?string $color = null): void
    {
        if (! $companyId) {
            return;
        }
        $this->notifyCompany(Company::find($companyId), $module, $title, $fields, $color);
    }

    /**
     * @deprecated Use notifyCompany() — kept for callers that haven't been
     * migrated to the per-company flow. Falls back to the static config
     * webhook map (services.slack.webhooks.{channel}).
     */
    public function notify(string $channel, string $title, array $fields = [], ?string $color = null): void
    {
        $url = config("services.slack.webhooks.{$channel}");
        if (! $url) {
            return;
        }

        $this->postWebhook(
            $url,
            $title,
            $fields,
            $color ?? ($channel === self::CHANNEL_ADVANCES ? '#facc15' : '#3b82f6'),
            $channel,
        );
    }

    public static function moduleEnabled(Company $company, string $module): bool
    {
        $modules = $company->slack_modules;
        if ($modules === null) {
            return true;
        }
        if (! is_array($modules)) {
            return true;
        }

        return (bool) ($modules[$module] ?? false);
    }

    private function postWebhook(string $url, string $title, array $fields, string $color, string $context): void
    {
        // Rows written before the URL was validated — or by any path that
        // skipped the form — still get checked here, because this is the line
        // that actually makes the request.
        if ($reason = OutboundUrl::reasonItIsUnsafe($url)) {
            Log::warning('SlackNotifier refused an unsafe webhook URL', [
                'context' => $context,
                'reason' => $reason,
            ]);

            return;
        }

        $blocks = [];
        foreach ($fields as $label => $value) {
            if ($value === null || $value === '') {
                continue;
            }
            $blocks[] = "*{$label}:* {$value}";
        }

        $payload = [
            'attachments' => [[
                'color' => $color,
                'blocks' => [
                    ['type' => 'header', 'text' => ['type' => 'plain_text', 'text' => $title]],
                    [
                        'type' => 'section',
                        'text' => ['type' => 'mrkdwn', 'text' => implode("\n", $blocks) ?: '_(no details)_'],
                    ],
                ],
            ]],
        ];

        try {
            Http::timeout(4)->post($url, $payload);
        } catch (\Throwable $e) {
            Log::warning('SlackNotifier failed', [
                'context' => $context,
                'error' => $e->getMessage(),
            ]);
        }
    }
}

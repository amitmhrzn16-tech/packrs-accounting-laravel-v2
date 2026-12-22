<?php

namespace App\Mcp;

use App\Models\User;

/**
 * The screens of one part of the app, behind one tool.
 *
 * There are some sixty lists and reports in this app that had no tool, and a
 * model picks badly from a list that long. So they are gathered by the part of
 * the business they belong to, with `view` choosing the screen, and each person
 * is offered only the views they could open in the browser.
 */
final class ScreenTool extends McpTool
{
    /** What each argument is, once, whichever views take it. */
    private const ARGUMENTS = [
        'from' => ['type' => 'string', 'description' => 'From this day (YYYY-MM-DD, inclusive).'],
        'to' => ['type' => 'string', 'description' => 'To this day (YYYY-MM-DD, inclusive).'],
        'date' => ['type' => 'string', 'description' => 'One day (YYYY-MM-DD).'],
        'as_of' => ['type' => 'string', 'description' => 'The day to stand on (YYYY-MM-DD).'],
        'month' => ['type' => 'string', 'description' => 'One Gregorian month (YYYY-MM).'],
        'status' => ['type' => 'string', 'description' => 'Only rows with this status; each view says which it has.'],
        'type' => ['type' => 'string', 'description' => 'Only rows of this type; each view says which it has.'],
        'search' => ['type' => 'string', 'description' => 'Part of a name or number.'],
        'id' => ['type' => 'string', 'description' => 'The `id` of one record, from the view that lists it.'],
        'staff_id' => ['type' => 'string', 'description' => 'One person, by the `staff_id` other views show.'],
        'vendor_id' => ['type' => 'string', 'description' => 'One vendor, by its `id` in the vendors view.'],
        'vendor_name' => ['type' => 'string', 'description' => 'One vendor, by name.'],
        'rider' => ['type' => 'string', 'description' => 'One rider, by the name the DMS uses.'],
        'bank_account_id' => ['type' => 'string', 'description' => 'One bank account, by its `id`.'],
        'matched' => ['type' => 'boolean', 'description' => 'Only lines that are, or are not, matched to an entry.'],
        'active' => ['type' => 'boolean', 'description' => 'Only active, or only inactive, records.'],
        'module' => ['type' => 'string', 'description' => 'Only this module, by its key, e.g. expense_vouchers.'],
        'action' => ['type' => 'string', 'description' => 'Only this action, e.g. created, updated, approved.'],
        'period' => ['type' => 'string', 'enum' => ['daily', 'weekly', 'monthly'], 'description' => 'How to group the report.'],
        'dataset' => ['type' => 'string', 'description' => 'Which of the shop\'s lists.'],
        'page' => ['type' => 'integer', 'minimum' => 1, 'description' => 'Page of a long list. Defaults to 1.'],
        'rows' => ['type' => 'integer', 'minimum' => 1, 'maximum' => ToolRegistry::SCREEN_PAGE_CAP,
            'description' => 'Rows to a page, up to '.ToolRegistry::SCREEN_PAGE_CAP.'. Defaults to '.self::ROWS.'.'],
    ];

    private const ROWS = 50;

    /** Laravel's paging furniture; what is worth keeping is said in our own words. */
    private const PAGING = [
        'data', 'current_page', 'last_page', 'per_page', 'total', 'first_page_url', 'last_page_url',
        'next_page_url', 'prev_page_url', 'path', 'links', 'from', 'to',
    ];

    /** @param  list<ScreenView>  $views */
    public function __construct(
        string $name,
        string $title,
        private readonly string $intro,
        private readonly array $views,
    ) {
        parent::__construct(
            name: $name,
            title: $title,
            description: self::descriptionOf($intro, $views),
            inputSchema: self::schemaOf($views),
            module: '',
            action: 'view',
            permission: null,
            handler: fn (array $args) => $this->answer($args),
        );
    }

    /** @return list<ScreenView> */
    public function views(): array
    {
        return $this->views;
    }

    /** Any one view is enough to be offered the tool. */
    public function deniedReason(User $user, string $companyId): ?string
    {
        $first = null;

        foreach ($this->views as $view) {
            $reason = $view->deniedReason($user, $companyId);
            if ($reason === null) {
                return null;
            }
            $first ??= $reason;
        }

        return $first;
    }

    /** Only the views this person can open are named to them. */
    public function describeFor(User $user, string $companyId): array
    {
        $open = array_values(array_filter(
            $this->views,
            fn (ScreenView $view) => $view->deniedReason($user, $companyId) === null,
        ));

        return [
            'description' => self::descriptionOf($this->intro, $open),
            'inputSchema' => self::schemaOf($open),
        ] + $this->describe();
    }

    private function answer(array $args): array
    {
        $user = request()->user();
        $companyId = app('currentCompany')->id;

        $name = $args['view'] ?? null;
        $view = null;
        foreach ($this->views as $candidate) {
            if ($candidate->name === $name || $name === null) {
                $view = $candidate;
                break;
            }
        }

        if ($view === null) {
            throw new \InvalidArgumentException('"view" is one of '
                .implode(', ', array_map(fn (ScreenView $v) => $v->name, $this->views)).'.');
        }

        if ($view->deniedReason($user, $companyId) !== null) {
            throw new \InvalidArgumentException("You do not have access to \"{$view->name}\" in this company."
                .' This connector can only reach what its owner can open in the app.');
        }

        unset($args['view']);
        $args = array_filter($args, fn ($v) => $v !== null && $v !== '');

        foreach ($view->required as $required) {
            if (! isset($args[$required])) {
                throw new \InvalidArgumentException("\"{$view->name}\" needs \"{$required}\".");
            }
        }

        $path = [];
        $query = [];
        $notUsed = [];

        foreach ($args as $argument => $value) {
            if (in_array($argument, ['page', 'rows'], true) && $view->paged) {
                continue;
            }
            $target = $view->filters[$argument] ?? null;
            if ($target === null) {
                $notUsed[] = $argument;
            } elseif (str_starts_with($target, '{')) {
                $path[trim($target, '{}')] = (string) $value;
            } else {
                $query[$target] = is_bool($value) ? (int) $value : $value;
            }
        }

        if ($view->paged) {
            $query['page'] = max(1, (int) ($args['page'] ?? 1));
            $query['per_page'] = min(ToolRegistry::SCREEN_PAGE_CAP, max(1, (int) ($args['rows'] ?? self::ROWS)));
        }

        if ($view->prepare) {
            $query = ($view->prepare)($query);
        }

        $maySeePay = $user->hasFeatureAccess($companyId, 'salary', 'view');
        $answer = PrivateDetails::without(
            $this->tidy(AppRoute::call('GET', $view->uri, $path, $query), $view),
            $maySeePay,
        );

        // A filter this view has no use for is said, not swallowed: an answer
        // about every date that was asked about one reads like the right one.
        return ['view' => $view->name]
            + ($notUsed !== [] ? ['not_used' => 'This view has no '.implode(', ', $notUsed).', so the answer is not narrowed by it.'] : [])
            + $answer;
    }

    private function tidy(array $answer, ScreenView $view): array
    {
        $answer = $this->trim($answer, $view);

        if (! array_key_exists('current_page', $answer) || ! is_array($answer['data'] ?? null)) {
            return array_is_list($answer) ? ['rows' => $answer, 'showing' => count($answer)] : $answer;
        }

        $page = (int) $answer['current_page'];
        $last = (int) ($answer['last_page'] ?? $page);

        return [
            'total' => $answer['total'] ?? null,
            'page' => $page,
            'pages' => $last,
            'next_page' => $page < $last ? $page + 1 : null,
            'showing' => count($answer['data']),
        ] + array_diff_key($answer, array_flip(self::PAGING)) + ['rows' => $answer['data']];
    }

    /** Leave out what says nothing: empty columns, housekeeping dates, and what the view asks to drop. */
    private function trim(array $data, ScreenView $view): array
    {
        $out = [];
        foreach ($data as $key => $value) {
            if (is_string($key)
                && ($value === null
                    || in_array($key, ['company_id', 'updated_at', 'deleted_at'], true)
                    || in_array($key, $view->drop, true))) {
                continue;
            }
            if (is_array($value)) {
                $value = $this->trim($value, $view);
            } elseif ($view->maskNumbers && in_array($key, ['description', 'particulars', 'remarks', 'narration'], true)) {
                $value = PrivateDetails::maskNumbers((string) $value);
            }
            $out[$key] = $value;
        }

        return $out;
    }

    /** @param  list<ScreenView>  $views */
    private static function descriptionOf(string $intro, array $views): string
    {
        $lines = array_map(function (ScreenView $view) {
            $takes = array_map(
                fn (string $a) => in_array($a, $view->required, true) ? "{$a} (needed)" : $a,
                array_keys($view->filters),
            );

            return "- {$view->name}: {$view->about}".($takes !== [] ? ' Takes '.implode(', ', $takes).'.' : '');
        }, $views);

        return $intro." Amounts are in NPR. Changes nothing.\nChoose a `view`:\n".implode("\n", $lines);
    }

    /** @param  list<ScreenView>  $views */
    private static function schemaOf(array $views): array
    {
        $properties = [
            'view' => [
                'type' => 'string',
                'enum' => array_map(fn (ScreenView $v) => $v->name, $views),
                'description' => 'Which list or report.',
            ],
        ];

        $taken = array_merge(...array_map(fn (ScreenView $v) => array_keys($v->filters), $views ?: [new ScreenView('', '', '')]));
        if (array_filter($views, fn (ScreenView $v) => $v->paged) !== []) {
            array_push($taken, 'page', 'rows');
        }

        foreach (self::ARGUMENTS as $name => $schema) {
            if (in_array($name, $taken, true)) {
                $properties[$name] = $schema;
            }
        }

        return [
            'type' => 'object',
            'properties' => $properties,
            'required' => ['view'],
            'additionalProperties' => false,
        ];
    }
}

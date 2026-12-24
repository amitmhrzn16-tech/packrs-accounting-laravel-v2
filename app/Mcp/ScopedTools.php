<?php

namespace App\Mcp;

use App\Models\McpConnection;

/** The few tools of a connector made for one job. It is offered these and no others. */
abstract class ScopedTools
{
    /** @return list<McpTool> */
    abstract public function all(): array;

    /** The set a scope names. A name we do not know is no tools. */
    public static function for(?string $scope): ?self
    {
        return match ($scope) {
            McpConnection::HR_AGENT => app(HrAgentTools::class),
            McpConnection::LABEL_READER => app(LabelTools::class),
            default => null,
        };
    }

    /** @return list<McpTool> */
    public function forConnection(McpConnection $connection): array
    {
        return array_values(array_filter(
            $this->all(),
            fn (McpTool $tool) => $tool->allows($connection->user, $connection->company_id)
                && (! $tool->writes || WriteTools::refusal($connection) === null),
        ));
    }

    public function find(string $name): ?McpTool
    {
        foreach ($this->all() as $tool) {
            if ($tool->name === $name) {
                return $tool;
            }
        }

        return null;
    }
}

<?php

namespace App\Services\Vendors\Keys;

use App\Models\VendorKey;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

/** One use of a vendor's key: may it, is there room today, do it, and write down that it was used. */
final class VendorKeyCall
{
    public function __construct(private VendorTools $tools) {}

    /** @return array{status: int, body: array<string, mixed>} */
    public function run(VendorKey $key, string $tool, array $input, ?string $ip): array
    {
        [$outcome, $status, $body] = $this->answer($key, $tool, $input);
        $key->uses()->create(['tool' => mb_substr($tool, 0, 60), 'outcome' => $outcome, 'ip' => $ip]);

        return ['status' => $status, 'body' => $body];
    }

    /** @return array{0: string, 1: int, 2: array<string, mixed>} */
    private function answer(VendorKey $key, string $tool, array $input): array
    {
        // One answer for a tool that isn't there and one nobody ticked, so a key can't be used to learn what exists.
        if (! isset(VendorTools::all()[$tool]) || ! in_array($tool, $key->tools ?? [], true)) {
            return ['not_allowed', 403, ['message' => 'This key can\'t do that. Packrs can allow it.']];
        }
        if ($this->usedToday($key) >= $key->daily_limit) {
            return ['over_limit', 429, ['message' => "This key has reached its {$key->daily_limit} uses for today. It opens again at midnight, Nepal time."]];
        }

        try {
            return ['ok', 200, $this->tools->run($tool, new VendorScope($key->vendor), $input)];
        } catch (ValidationException $e) {
            return ['bad_input', 422, ['message' => collect($e->errors())->flatten()->implode(' ')]];
        } catch (\InvalidArgumentException $e) {
            return ['bad_input', 422, ['message' => $e->getMessage()]];
        } catch (HttpExceptionInterface $e) {
            return ['refused', $e->getStatusCode(), ['message' => $e->getMessage()]];
        } catch (\Throwable $e) {
            // The message can hold a query with values in it, so it goes to our log and not to the vendor.
            Log::error('A vendor key\'s tool failed', ['tool' => $tool, 'key' => $key->id, 'exception' => $e]);

            return ['failed', 500, ['message' => 'Something went wrong here. Packrs can see it in the log.']];
        }
    }

    public function usedToday(VendorKey $key): int
    {
        return $key->uses()->where('created_at', '>=', CarbonImmutable::now('Asia/Kathmandu')->startOfDay()->utc())->count();
    }
}

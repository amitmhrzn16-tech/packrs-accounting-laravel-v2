<?php

namespace App\Services\Vendors\NewVendor;

use App\Models\DmsSyncConfig;
use App\Services\Dms\ScrapingDmsClient;
use GuzzleHttp\Psr7\MultipartStream;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Sleep;
use RuntimeException;

/** Reading the DMS's pages and sending its forms the way a browser would. */
abstract class DmsPanel
{
    /** The panel answers one request per session, and slowly. */
    private const PAUSE_MS = 400;

    private const SECONDS = 180;

    private ?PendingRequest $session = null;

    public function __construct(private readonly ScrapingDmsClient $panel, private readonly ?DmsSyncConfig $config) {}

    /** @param list<string> $needed without these it is not the form this was written for */
    protected function formWith(string $path, array $needed): \DOMXPath
    {
        $x = $this->page($path);
        $missing = array_filter($needed, fn ($n) => $x->query("//*[@name=\"{$n}\"]")->length === 0);
        if ($missing !== []) {
            throw new SaidNo('The DMS form has changed ('.implode(', ', $missing).' not found). Nothing was sent.');
        }

        return $x;
    }

    /**
     * Sends a form once. Whether it was taken is settled by looking at the list.
     *
     * @param  string  $field  one that only this form has
     * @param  array<string, array{name: string, type: string, contents: string}>  $files
     */
    protected function send(string $path, \DOMXPath $x, array $fields, string $field, string $what, array $files = []): void
    {
        $body = $this->asSentByABrowser($x, $fields, $field, $files);
        Sleep::for(self::PAUSE_MS)->milliseconds();
        try {
            // Named here in full: signing in left its own content type on the session, and the DMS then reads no field at all.
            $res = $this->session()->withBody($body, 'multipart/form-data; boundary='.$body->getBoundary())->post($this->base().$path);
        } catch (ConnectionException) {
            throw new NoAnswer("The DMS did not answer after the {$what} was sent.");
        }
        [$status, $body] = [$res->status(), $res->body()];
        // The form again, with what it did not like. Anything else is settled by looking at the list.
        if ($status === 200 && str_contains($body, "name=\"{$field}\"")) {
            $said = trim((string) $this->load($body)->query('//*[contains(@class, "alert-danger") or contains(@class, "error")]')->item(0)?->textContent);
            if ($said !== '') {
                throw new SaidNo("The DMS did not take it: {$said}");
            }
        }
        if ($status >= 500) {
            throw new NoAnswer("The DMS answered with error {$status}.");
        }
    }

    /** The forms have room for files. A browser sends those fields too, empty. */
    private function asSentByABrowser(\DOMXPath $x, array $fields, string $field, array $files): MultipartStream
    {
        $parts = array_map(fn ($name, $value) => ['name' => $name, 'contents' => (string) $value], array_keys($fields), $fields);
        foreach ($x->query("//form[.//*[@name=\"{$field}\"]]//input[@type=\"file\"]/@name") as $input) {
            $file = $files[$input->nodeValue] ?? ['name' => '', 'type' => 'application/octet-stream', 'contents' => ''];
            $name = addcslashes($input->nodeValue, '"\\');
            $parts[] = ['name' => $input->nodeValue, 'contents' => $file['contents'], 'headers' => [
                'Content-Disposition' => "form-data; name=\"{$name}\"; filename=\"{$file['name']}\"", 'Content-Type' => $file['type']]];
        }

        return new MultipartStream($parts);
    }

    /** The one choice with this name, or nothing is sent. */
    protected function pick(\DOMXPath $x, string $select, string $name): string
    {
        $hits = [];
        foreach ($x->query("//select[@name=\"{$select}\"]/option") as $o) {
            if (mb_strtolower(trim($o->textContent)) === mb_strtolower($name)) {
                $hits[] = $o->getAttribute('value');
            }
        }

        return count($hits) === 1 && $hits[0] !== '' ? $hits[0]
            : throw new SaidNo("The DMS form has no single \"{$name}\" to choose under {$select}. Nothing was sent.");
    }

    protected function page(string $path, array $query = []): \DOMXPath
    {
        Sleep::for(self::PAUSE_MS)->milliseconds();
        try {
            /** @var Response $res */
            $res = $this->session()->get($this->base().$path, $query);
        } catch (ConnectionException) {
            throw new NotReached('The DMS did not answer in time.');
        }
        if (! $res->successful()) {
            throw new NotReached("The DMS answered with error {$res->status()}.");
        }
        if (str_contains($res->body(), 'name="password"')) {
            $this->session = null;
            throw new NotReached('The DMS signed us out.');
        }

        return $this->load($res->body());
    }

    private function base(): string
    {
        return rtrim((string) $this->config?->dms_base_url, '/');
    }

    /** A copy: what one request adds must not stay for the next. The cookies are shared. */
    private function session(): PendingRequest
    {
        if ($this->base() === '') {
            throw new SaidNo('The DMS is not set up under DMS Sync.');
        }
        try {
            $this->session ??= $this->panel->openSession($this->config);
        } catch (RuntimeException|ConnectionException) {
            throw new NotReached('Signing in to the DMS did not work.');
        }

        return (clone $this->session)->timeout(self::SECONDS);
    }

    /** A hidden value of the form that has $field. */
    protected function value(\DOMXPath $x, string $field, string $name): string
    {
        return $x->query("//form[.//*[@name=\"{$field}\"]]//input[@name=\"{$name}\"]/@value")->item(0)?->nodeValue ?? '';
    }

    private function load(string $html): \DOMXPath
    {
        $doc = new \DOMDocument;
        $was = libxml_use_internal_errors(true);
        $doc->loadHTML('<?xml encoding="UTF-8">'.($html ?: '<p></p>'));
        libxml_clear_errors();
        libxml_use_internal_errors($was);

        return new \DOMXPath($doc);
    }
}

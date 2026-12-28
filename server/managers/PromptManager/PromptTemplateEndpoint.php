<?php

/**
 * Answers /api/v1/prompt-templates: the template list, one template's snapshot, and saving or resetting an addition.
 *
 * GET    prompt-templates                 the nine templates without text, with their addition state
 * GET    prompt-templates/csv/export    UTF-8 CSV in a JSON envelope
 * POST   prompt-templates/csv/preview   validate and compare the supplied CSV
 * POST   prompt-templates/csv/apply     save selected rows with the revision tags from preview
 * GET    prompt-templates/{id}            one template's shipped text and, for protected requests, its addition
 * PUT    prompt-templates/{id}/override   {"addition": "..."} with If-Match; saves and answers the new snapshot
 * DELETE prompt-templates/{id}/override   with If-Match; resets to the shipped text, keeping the old addition
 * PUT or DELETE prompt-templates/{id}/tokens  Save a decimal output budget or restore the default with If-Match.
 * PUT    prompt-templates/{id}/fixed      {"addition": "..."} with If-Match; replaces the template's fixed instructions
 * DELETE prompt-templates/{id}/fixed      with If-Match; goes back to the shipped fixed instructions
 *
 * Saved and previous additions are shown, and writes allowed, only for a
 * request LocalAccess allows (a user the web server logged in, or this
 * machine). A write must also come from the UI page (SameOriginRequest with
 * the "prompt-templates" marker). Every answer is JSON with Cache-Control:
 * no-store. Writes need the snapshot's strong ETag in If-Match: 428 without
 * it, 412 when the state changed. Invalid text is 422, a read-only template
 * 405, an unknown one 404, an unusable store 503. Errors answer
 * {"error", "code"} with fixed text and never echo the request body.
 * A write answers the snapshot read after it plus "written", the revision
 * the write produced; when override.revision differs, a later write has
 * already replaced it.
 */
declare(strict_types=1);

namespace Chim\Managers\PromptManager;

use Chim\Core\DbManager\Database;
use Chim\Lib\LocalAccess;
use Chim\Lib\Logger;
use Chim\Lib\SameOriginRequest;
use Closure;
use InvalidArgumentException;
use JsonException;
use Throwable;

final class PromptTemplateEndpoint
{
    public const MARKER = 'prompt-templates';

    public const MAX_BODY_BYTES = 24576;

    // Refusals by code: HTTP status and the fixed text shown.
    public const ERRORS = [
        'not_found' => [404, 'There is no prompt template with this ID.'],
        'method_not_allowed' => [405, 'This method is not allowed here.'],
        'read_only' => [405, 'This template accepts no addition.'],
        'forbidden' => [403, 'The server refused this request.'],
        'invalid_origin' => [403, 'The request must come from the Prompts Manager page.'],
        'unsupported_media_type' => [415, 'The request must be JSON.'],
        'length_required' => [411, 'Content-Length is required.'],
        'too_large' => [413, 'The request is larger than 4 KiB.'],
        'precondition_required' => [428, 'If-Match with the current ETag is required.'],
        'stale' => [412, 'The addition changed since it was loaded. Reload it and review before saving again.'],
        'invalid_input' => [422, 'The body must be a JSON object with one text field, "addition".'],
        'store_unavailable' => [503, 'Additions cannot be saved on this server right now.'],
        'unavailable' => [500, 'The prompt templates could not be read.'],
    ];

    private readonly PromptTemplateOverrides $overrides;

    // Whether the shared database must be booted before the store is used; not when tests pass a store.
    private readonly bool $bootDatabase;

    /**
     * @param Closure(int): (string|false) $readBody Reads at most the given number of bytes of the request body.
     */
    public function __construct(
        private readonly PromptTemplateCatalog $catalog = new PromptTemplateCatalog(),
        ?PromptTemplateOverrides $overrides = null,
        private readonly ?Closure $readBody = null,
    ) {
        $this->bootDatabase = $overrides === null;
        $this->overrides = $overrides ?? new PromptTemplateOverrides($catalog);
    }

    /**
     * Answers the current request and sends the answer; for api/index.php.
     *
     * @param array<string, mixed> $server
     */
    public static function dispatch(array $server, string $method, string $route): void
    {
        $response = (new self())->handle($server, $method, $route);
        http_response_code($response['status']);
        foreach ($response['headers'] as $name => $value) {
            header("{$name}: {$value}");
        }
        echo json_encode($response['body'], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }

    /**
     * Answers one request as a status, headers and JSON body, without sending anything.
     *
     * @param array<string, mixed> $server
     * @return array{status: int, headers: array<string, string>, body: array<string, mixed>}
     */
    public function handle(array $server, string $method, string $route): array
    {
        try {
            if (in_array($route, ['prompt-templates/csv/export', 'prompt-templates/csv/preview', 'prompt-templates/csv/apply'], true)) {
                return $this->transfer($server, $method, $route);
            }
            if (preg_match('#^prompt-templates(?:/([a-z][a-z0-9_]{0,79})(/override|/fixed|/tokens)?)?$#D', $route, $match) !== 1) {
                return self::refusal('not_found');
            }
            $id = $match[1] ?? '';
            $isOverride = ($match[2] ?? '') !== '';
            $slot = match ($match[2] ?? '') {
                '/tokens' => PromptTokenLimits::slot($id),
                '/fixed' => $id . PromptWording::FIXED_SUFFIX,
                default => $id,
            };
            if ($id === '') {
                return $method === 'GET' ? $this->listing($server) : self::refusal('method_not_allowed', 'GET');
            }
            if (!PromptTemplateCatalog::isListed($id)) {
                return self::refusal('not_found');
            }
            if (!$isOverride) {
                return $method === 'GET' ? $this->detail($server, $id) : self::refusal('method_not_allowed', 'GET');
            }
            if ($slot === null || !PromptTemplateCatalog::isEditable($slot) || $this->catalog->detail($slot) === null) {
                return self::refusal('read_only', 'GET');
            }
            if ($method !== 'PUT' && $method !== 'DELETE') {
                return self::refusal('method_not_allowed', 'PUT, DELETE');
            }

            return $this->write($server, $method, $id, $slot);
        } catch (Throwable $exception) {
            // Only the class is logged: a message could hold SQL or request text.
            Logger::log(Logger::ERROR, 'PromptTemplateEndpoint', 'Request failed (' . $exception::class . ').');

            return self::refusal('unavailable');
        }
    }

    /** Export saved wording or check a bounded CSV before applying its selected revisions. */
    private function transfer(array $server, string $method, string $route): array {
        $export = $route === 'prompt-templates/csv/export';
        $allowed = $export ? 'GET' : 'POST';
        if ($method !== $allowed) {
            return self::refusal('method_not_allowed', $allowed);
        }
        if (!LocalAccess::allows($server)) {
            return self::refusal('forbidden');
        }
        if (!$export && !SameOriginRequest::check($server, self::MARKER)) {
            return self::refusal('invalid_origin');
        }
        if ($this->storeStatus() !== 'ready') {
            return self::refusal('store_unavailable');
        }
        $csv = new PromptCsv($this->catalog, $this->overrides);
        try {
            if ($export) {
                return self::answer(200, ['csv' => $csv->export()]);
            }
            // Leave room for JSON escaping and the per-row revision tags around a 4 MiB file.
            $limit = 9 * 1024 * 1024;
            $declared = (string) ($server['CONTENT_LENGTH'] ?? '');
            if (!ctype_digit($declared)) {
                return self::refusal('length_required');
            }
            if ((int) $declared > $limit) {
                return self::answer(413, ['error' => 'Choose a prompt CSV up to 4 MiB.']);
            }
            $body = $this->readBody($limit + 1);
            $input = is_string($body) && strlen($body) === (int) $declared ? json_decode($body, true, 4) : null;
            if (!is_string($input['csv'] ?? null)) {
                throw new InvalidArgumentException('Expected a prompt CSV.');
            }
            if ($route === 'prompt-templates/csv/preview') {
                return self::answer(200, ['changes' => $csv->preview($input['csv'])]);
            }
            if (!is_array($input['selected'] ?? null)) {
                throw new InvalidArgumentException('Select the prompts to import.');
            }

            return self::answer(200, $csv->apply($input['csv'], $input['selected']));
        } catch (InvalidArgumentException $error) {
            return self::answer(422, ['error' => $error->getMessage(), 'code' => 'invalid_csv']);
        }
    }

    /**
     * Answers the list: every template without its text, and each addition's state for protected requests.
     *
     * @param array<string, mixed> $server
     */
    private function listing(array $server): array
    {
        $catalog = $this->catalog->summaries();
        $protected = LocalAccess::allows($server);
        $store = $this->storeStatus();
        $ids = array_column(array_filter($catalog['templates'], static fn (array $entry): bool => $entry['editable']), 'id');
        $fixedIds = array_map(static fn (array $entry): string => $entry['id'] . PromptWording::FIXED_SUFFIX,
            array_filter($catalog['templates'], static fn (array $entry): bool => $entry['has_fixed']));
        $stored = $protected && $store === 'ready' ? $this->overrides->readMany([...$ids, ...$fixedIds]) : [];
        foreach ($catalog['templates'] as &$entry) {
            $entry['override'] = $entry['editable']
                ? $this->override($entry['id'], $protected, $store, false, $stored[$entry['id']] ?? null)
                : null;
            $fixed = $entry['id'] . PromptWording::FIXED_SUFFIX;
            $entry['fixed'] = $entry['has_fixed'] ? $this->override($fixed, $protected, $store, false, $stored[$fixed] ?? null) : null;
        }
        unset($entry);

        return self::answer(200, $catalog + ['access' => ['protected' => $protected, 'store' => $store]]);
    }

    /**
     * Answers one template's snapshot, with its ETag when it can be written.
     *
     * @param array<string, mixed> $server
     */
    private function detail(array $server, string $id): array
    {
        $protected = LocalAccess::allows($server);
        $store = (PromptTemplateCatalog::isEditable($id) || PromptTokenLimits::slot($id) !== null)
            ? $this->storeStatus() : 'not_applicable';

        return $this->snapshot($id, $protected, $store);
    }

    /**
     * Checks a PUT or DELETE, then saves or resets the wording or fixed instructions ($slot) with compare-and-set on its revision.
     *
     * @param array<string, mixed> $server
     */
    private function write(array $server, string $method, string $id, string $slot): array
    {
        if (!LocalAccess::allows($server)) {
            return self::refusal('forbidden');
        }
        $contentType = strtolower(trim(explode(';', (string) ($server['CONTENT_TYPE'] ?? ''))[0]));
        if ($contentType !== 'application/json') {
            return self::refusal('unsupported_media_type');
        }
        if (!SameOriginRequest::check($server, self::MARKER)) {
            return self::refusal('invalid_origin');
        }
        $declared = (string) ($server['CONTENT_LENGTH'] ?? '');
        if ($declared !== '' && (!ctype_digit($declared) || (int) $declared > self::MAX_BODY_BYTES)) {
            return self::refusal(ctype_digit($declared) ? 'too_large' : 'length_required');
        }
        if ($method === 'PUT' && $declared === '') {
            return self::refusal('length_required');
        }
        if ($this->storeStatus() !== 'ready') {
            return self::refusal('store_unavailable');
        }
        $ifMatch = $server['HTTP_IF_MATCH'] ?? null;
        if (!is_string($ifMatch) || trim($ifMatch) === '') {
            return self::refusal('precondition_required');
        }
        $overrides = $this->overrides;
        $expected = $overrides->revisionFromEtag($slot, $ifMatch);
        if ($expected === null) {
            return self::refusal('stale');
        }

        if ($method === 'DELETE') {
            $revision = $overrides->reset($slot, $expected);
        } else {
            $body = $this->readBody(self::MAX_BODY_BYTES + 1);
            if ($body === false || strlen($body) > self::MAX_BODY_BYTES) {
                return self::refusal($body === false ? 'invalid_input' : 'too_large');
            }
            $addition = self::additionFrom($body);
            if ($addition === null) {
                return self::refusal('invalid_input');
            }
            if (PromptTokenLimits::definition($slot) !== null && !PromptTokenLimits::valid($addition)) {
                return self::answer(422, ['error' => 'Enter a whole number from 1 to 32,000.', 'code' => 'invalid_tokens']);
            }
            [$text, $error] = PromptTemplateOverrides::validate($addition, $this->catalog->detail($slot)['placeholders'] ?? []);
            if ($text === null) {
                return self::answer(422, ['error' => PromptTemplateOverrides::INVALID[$error], 'code' => $error]);
            }
            $revision = $overrides->save($slot, $text, $expected);
        }

        if ($revision === null) {
            return self::refusal('stale');
        }
        $answer = $this->snapshot($id, true, 'ready');
        $answer['body']['written'] = $revision;

        return $answer;
    }

    /**
     * Builds one template's full snapshot answer; the ETag header is set only when it can be written.
     */
    private function snapshot(string $id, bool $protected, string $store): array
    {
        $template = $this->catalog->detail($id);
        $override = $template['editable'] ? $this->override($id, $protected, $store, true) : null;
        $fixedId = $id . PromptWording::FIXED_SUFFIX;
        $fixed = ($template['fixed_text'] ?? '') !== '' && PromptTemplateCatalog::isEditable($fixedId)
            ? $this->override($fixedId, $protected, $store, true) : null;
        $slot = PromptTokenLimits::slot($id);
        $limit = $slot === null ? null : PromptTokenLimits::definition($slot)
            + $this->override($slot, $protected, $store, true);
        $headers = is_string($override['etag'] ?? null) ? ['ETag' => $override['etag']] : [];

        return self::answer(200, ['template' => $template, 'override' => $override, 'fixed' => $fixed, 'token_limit' => $limit,
            'access' => ['protected' => $protected, 'store' => $store]], $headers);
    }

    /**
     * Describes an editable template's addition; text and the ETag only for protected requests on a ready store.
     *
     * @return array<string, mixed>
     */
    private function override(string $id, bool $protected, string $store, bool $withText, ?array $stored = null): array
    {
        $override = [
            'writable' => false,
            'state' => null,
            'revision' => null,
            'etag' => null,
            'label' => PromptTemplateOverrides::LABEL,
            'limits' => ['characters' => PromptTemplateOverrides::MAX_CHARACTERS, 'bytes' => self::MAX_BODY_BYTES,
                'placeholders' => $this->catalog->detail($id)['placeholders'] ?? []],
        ];
        if (!$protected || $store !== 'ready') {
            return $override;
        }
        $stored ??= $this->overrides->read($id);
        $etag = $this->overrides->etag($id, $stored['revision']);
        $override = ['writable' => $etag !== null, 'state' => $stored['state'], 'revision' => $stored['revision'], 'etag' => $etag] + $override;
        if ($withText) {
            $override['addition'] = $stored['addition'];
            $override['previous'] = $stored['previous'];
            $override['previous_wording_mode'] = $stored['previous_wording_mode'];
            $override['wording_mode'] = $stored['wording_mode'];
            // The literal block the prompt gets after the shipped text; placeholders stay as written.
            $override['effective_block'] = $stored['state'] === 'active' ? ($stored['wording_mode'] === 'append' ? PromptTemplateOverrides::block($stored['addition']) : $stored['addition']) : null;
        }

        return $override;
    }

    /**
     * Returns the "addition" text of a JSON body that holds nothing else, or null.
     */
    private static function additionFrom(string $body): ?string
    {
        try {
            $input = json_decode($body, true, 2, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            return null;
        }

        return is_array($input) && array_keys($input) === ['addition'] && is_string($input['addition']) ? $input['addition'] : null;
    }

    /**
     * Returns the store status, or 'unsupported' when the database cannot be booted.
     */
    private function storeStatus(): string
    {
        try {
            if ($this->bootDatabase) {
                Database::boot();
            }

            return $this->overrides->storeStatus();
        } catch (Throwable $exception) {
            Logger::log(Logger::ERROR, 'PromptTemplateEndpoint', 'The database could not be opened (' . $exception::class . ').');

            return 'unsupported';
        }
    }

    /**
     * Reads at most $maxBytes of the body, from php://input unless another reader was given.
     */
    private function readBody(int $maxBytes): string|false
    {
        return $this->readBody !== null
            ? ($this->readBody)($maxBytes)
            : file_get_contents('php://input', false, null, 0, $maxBytes);
    }

    /**
     * Builds a refusal from ERRORS, with an Allow header for 405.
     */
    private static function refusal(string $code, ?string $allow = null): array
    {
        [$status, $error] = self::ERRORS[$code];

        return self::answer($status, ['error' => $error, 'code' => $code], $allow === null ? [] : ['Allow' => $allow]);
    }

    /**
     * Builds an answer with the headers every answer of this API carries.
     *
     * @param array<string, mixed> $body
     * @param array<string, string> $headers
     */
    private static function answer(int $status, array $body, array $headers = []): array
    {
        return ['status' => $status, 'body' => $body, 'headers' => [
            'Content-Type' => 'application/json; charset=utf-8',
            'Cache-Control' => 'no-store',
            'X-Content-Type-Options' => 'nosniff',
        ] + $headers];
    }
}

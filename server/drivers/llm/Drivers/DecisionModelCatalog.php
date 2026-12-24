<?php

/**
 * The decision models CHIM knows, with the largest request each one takes.
 *
 * The list feeds the connector editor's model suggestions and the decision driver's size cap. A model
 * that is not listed may still be typed in; it gets the default cap. Caps derive from each model's
 * documented context at about 3 bytes per token, never above DecisionModelDriver::MAX_REQUEST_BYTES.
 * Models with a very small context are flagged so the editor can warn that large states are refused.
 */
declare(strict_types=1);

namespace Chim\Drivers\Llm\Drivers;

final class DecisionModelCatalog
{
    /** Model IDs: printable, no spaces, up to 200 bytes; the same rule as chat model IDs. */
    public const MODEL_PATTERN = '/\A[^\x00-\x20\x7f]{1,200}\z/';

    /** The cap for the very small context models (about 1,800 tokens). */
    private const SMALL_CONTEXT_BYTES = 4096;

    /**
     * Model ID => label, request cap in bytes and whether the context is small.
     *
     * @var array<string, array{label: string, max_request_bytes: int, small_context: bool}>
     */
    private const MODELS = [
        DecisionModelDriver::MODEL => ['label' => 'TypeSafe 1.13 (default)', 'max_request_bytes' => DecisionModelDriver::MAX_REQUEST_BYTES, 'small_context' => false],
        'typesafe/jev-latest' => ['label' => 'TypeSafe latest', 'max_request_bytes' => DecisionModelDriver::MAX_REQUEST_BYTES, 'small_context' => false],
        'typesafe/jev-1.14' => ['label' => 'TypeSafe 1.14', 'max_request_bytes' => DecisionModelDriver::MAX_REQUEST_BYTES, 'small_context' => false],
        'liquid/d1' => ['label' => 'Liquid D1', 'max_request_bytes' => DecisionModelDriver::MAX_REQUEST_BYTES, 'small_context' => false],
        'perplexity/pplx-decider-v1.2' => ['label' => 'Perplexity Decider 1.2', 'max_request_bytes' => DecisionModelDriver::MAX_REQUEST_BYTES, 'small_context' => false],
        'cloudflare/clef' => ['label' => 'Cloudflare Clef', 'max_request_bytes' => self::SMALL_CONTEXT_BYTES, 'small_context' => true],
        'cloudflare/clef-flash' => ['label' => 'Cloudflare Clef Flash', 'max_request_bytes' => self::SMALL_CONTEXT_BYTES, 'small_context' => true],
        'inception/mercury-decide' => ['label' => 'Inception Mercury Decide', 'max_request_bytes' => DecisionModelDriver::MAX_REQUEST_BYTES, 'small_context' => false],
        'baselabs/bison-1' => ['label' => 'Base Labs Bison 1', 'max_request_bytes' => DecisionModelDriver::MAX_REQUEST_BYTES, 'small_context' => false],
        'baselabs/groundhog-1' => ['label' => 'Base Labs Groundhog 1', 'max_request_bytes' => DecisionModelDriver::MAX_REQUEST_BYTES, 'small_context' => false],
    ];

    /**
     * Returns every known model in display order, for the connector editor.
     *
     * @return list<array{id: string, label: string, max_request_bytes: int, small_context: bool}>
     */
    public static function all(): array
    {
        $models = [];
        foreach (self::MODELS as $id => $model) {
            $models[] = ['id' => $id] + $model;
        }

        return $models;
    }

    /**
     * True when the model ID is one of the known decision models (case-insensitive, trimmed).
     */
    public static function has(string $model): bool
    {
        return isset(self::MODELS[strtolower(trim($model))]);
    }

    /**
     * Returns the largest request body the model takes; an unlisted model gets the default cap.
     */
    public static function maxRequestBytes(string $model): int
    {
        return self::MODELS[strtolower(trim($model))]['max_request_bytes'] ?? DecisionModelDriver::MAX_REQUEST_BYTES;
    }
}

<?php

/**
 * Thrown by a cache-only SentimentEvaluator when an answer would need a model request.
 */
declare(strict_types=1);

namespace Chim\Managers\SentimentManager;

use RuntimeException;

final class SentimentNotCached extends RuntimeException
{
}

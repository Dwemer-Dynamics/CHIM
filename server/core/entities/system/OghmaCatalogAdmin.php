<?php

/** Reviews and explicitly syncs only the bundled Oghma packages (the primary catalog and its supplements) through the native import contract. */
declare(strict_types=1);

namespace Chim\Core\Entities\System;

use Chim\Core\DbManager\Dao\OghmaArticleDAO;
use Chim\Core\DbManager\Dao\OghmaCatalogStateDAO;
use Chim\Core\DbManager\Editor\EditError;
use Chim\Managers\OghmaManager\OghmaImporter;
use DateTimeImmutable;
use DateTimeZone;
use ErrorException;
use InvalidArgumentException;

final class OghmaCatalogAdmin
{
    /** Reads marker, row counts and exact supplied categories together, without opening package files or starting an import. */
    public static function status(): array
    {
        return OghmaCatalogStateDAO::withLock(static function (): array {
            $status = self::statusSnapshot();
            $status['categories'] = OghmaArticleDAO::categories();

            return $status;
        });
    }

    /** Validates the fixed package again and binds explicit apply to the reviewed package and stored catalog. */
    public static function bundled(array $body, bool $apply): array
    {
        if (array_diff(array_keys($body), $apply ? ['preview_digest'] : []) !== []
            || ($apply && (!is_string($body['preview_digest'] ?? null) || preg_match('/\A[0-9a-f]{64}\z/', $body['preview_digest']) !== 1))) {
            throw new InvalidArgumentException('Preview accepts an empty object; apply requires only the reviewed preview_digest.');
        }
        // Filesystem warnings must fail the review without exposing server paths in a web response.
        set_error_handler(static function (int $severity): never {
            throw new ErrorException('Bundled Oghma package cannot be read.', 0, $severity);
        }, E_WARNING);
        try {
            $bundled = OghmaImporter::loadBundled();
            $package = $bundled['primary'];
        } catch (InvalidArgumentException|ErrorException) {
            throw EditError::invalid('The bundled Oghma package is unavailable or failed validation. No changes were made.');
        } finally {
            restore_error_handler();
        }

        return OghmaCatalogStateDAO::withLock(static function () use ($package, $bundled, $body, $apply): array {
            $status = self::statusSnapshot();
            $metadata = array_intersect_key($package, array_flip(['catalog_version', 'articles_sha256', 'manifest_sha256', 'row_count']));
            $plan = OghmaCatalogState::planImport($package);
            sort($plan['collisions'], SORT_STRING);
            // Each supplement is planned as it would import after the primary catalog (which it requires).
            $supplementPlans = [];
            foreach ($bundled['supplements'] as $name => $supplement) {
                $supplementPlans[$name] = OghmaCatalogState::planImport($supplement, $name);
                sort($supplementPlans[$name]['collisions'], SORT_STRING);
            }
            $checksums = OghmaArticleDAO::checksums();
            ksort($checksums, SORT_STRING);
            $digest = hash('sha256', json_encode([$metadata, $status, $plan, $supplementPlans, $checksums], JSON_THROW_ON_ERROR));
            if ($apply && !hash_equals($digest, $body['preview_digest'])) {
                throw EditError::conflict('The package or catalog changed. Review the bundled catalog again.');
            }
            if ($apply && !$plan['would_import']) {
                throw EditError::conflict('Custom-only topics collide with the bundled package. Resolve them explicitly; no catalog rows were changed.');
            }
            $supplementBlocked = array_filter($supplementPlans, static fn (array $supplementPlan): bool =>
                $supplementPlan['collisions'] !== [] || $supplementPlan['owned_elsewhere'] !== [] || $supplementPlan['subject_unknown_topics'] !== []);
            if ($apply && $supplementBlocked !== []) {
                throw EditError::conflict('Topics of a bundled supplement collide with your custom-only topics or another package. Resolve them explicitly; no catalog rows were changed.');
            }
            $inSync = $status['catalog_version'] === $metadata['catalog_version']
                && $status['articles_sha256'] === $metadata['articles_sha256']
                && $status['manifest_sha256'] === $metadata['manifest_sha256']
                && $status['package_row_count'] === $metadata['row_count']
                && $plan['inserted'] === 0 && $plan['updated'] === 0 && $plan['would_import'];
            $supplementSync = [];
            foreach ($bundled['supplements'] as $name => $supplement) {
                $stored = $status['supplements'][$name] ?? [];
                $supplementSync[$name] = ($stored['catalog_version'] ?? null) === $supplement['catalog_version']
                    && ($stored['articles_sha256'] ?? null) === $supplement['articles_sha256']
                    && $supplementPlans[$name]['inserted'] === 0 && $supplementPlans[$name]['updated'] === 0
                    && $supplementPlans[$name]['subjects']['inserted'] === 0 && $supplementPlans[$name]['subjects']['updated'] === 0
                    && $supplementPlans[$name]['reader_tags']['inserted'] === 0 && $supplementPlans[$name]['reader_tags']['updated'] === 0;
            }
            $supplementsInSync = !in_array(false, $supplementSync, true);
            $result = null;
            $supplementResults = [];
            if ($apply) {
                $now = new DateTimeImmutable('now', new DateTimeZone('UTC'));
                // A matching package is a true no-op; even the import marker timestamp stays unchanged.
                $result = $inSync ? ['catalog_version' => $metadata['catalog_version'], 'inserted' => 0, 'updated' => 0,
                    'unchanged' => $plan['unchanged'], 'kept_absent' => $plan['kept_absent'], 'custom_rows' => array_sum($status['custom_rows'])]
                    : OghmaCatalogState::importCatalog($package, $now);
                foreach ($bundled['supplements'] as $name => $supplement) {
                    // An unchanged supplement is left alone too, so its marker keeps its time.
                    $supplementResults[$name] = $supplementSync[$name] ? ['catalog_version' => $supplement['catalog_version'], 'inserted' => 0, 'updated' => 0]
                        : OghmaCatalogState::importCatalog($supplement, $now, $name);
                }
            }
            return ['applied' => $apply, 'validation' => 'passed', 'package' => $metadata, 'plan' => $plan,
                'supplement_plans' => $supplementPlans, 'supplement_results' => $supplementResults,
                'was_in_sync' => $inSync && $supplementsInSync, 'in_sync' => $apply || ($inSync && $supplementsInSync),
                'preview_digest' => $digest, 'result' => $result, 'status' => $apply ? self::statusSnapshot() : $status];
        });
    }

    /** Keeps digest ordering stable and includes the marker's full timestamp precision. */
    private static function statusSnapshot(): array
    {
        $status = OghmaCatalogState::status();
        ksort($status['custom_rows'], SORT_STRING);
        $status['imported_at'] = OghmaCatalogState::current()?->getImportedAt()?->format('Y-m-d\TH:i:s.uP');
        return $status;
    }
}

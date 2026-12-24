<?php

/** Imports one mod's CSV and builds a local animation patch without redistributing clips. */
declare(strict_types=1);

namespace Chim\Core\Entities\System;

use Chim\Core\DbManager\Dao\GestureVariantAdminDAO;
use Chim\Core\DbManager\Editor\EditError;
use RuntimeException;
use ZipArchive;

final class GesturePack
{
    private const HEADER = ['id', 'name', 'category', 'mod', 'animation', 'gender', 'enabled'];

    /** Only shipped filenames are addressable through the editor. */
    public static function presets(): array
    {
        return array_map('basename', glob(__DIR__ . '/../../../resources/gestures/*.csv') ?: []);
    }

    /** Supply the custom rows for the combined Animations table. */
    public static function clips(): array
    {
        return GestureVariantAdminDAO::clips();
    }

    /** Keep CSV transfer and patch generation behind the editor's same-origin check. */
    public static function transfer(array $body): array
    {
        $value = $body['value'] ?? null;
        if (!is_string($value) || count($body) !== 2) {
            throw EditError::invalid('Choose one animation pack.');
        }
        switch ($body['action'] ?? null) {
            case 'preview':
                $rows = self::parse($value);
                $existing = array_column(self::clips(), null, 'id');
                $removed = [];
                foreach ($existing as $id => $clip) {
                    if ($clip['mod'] === reset($rows)['mod'] && !isset($rows[$id])) {
                        $removed[] = ['id' => $clip['id'], 'name' => $clip['name'], 'category' => $clip['category']];
                    }
                }
                foreach ($rows as $id => &$row) {
                    if (isset($existing[$id]) && $existing[$id]['mod'] !== $row['mod']) {
                        throw EditError::conflict('An animation ID already belongs to another mod.');
                    }
                    $row['update'] = isset($existing[$id]);
                    $row['enabled'] = $existing[$id]['enabled'] ?? ($row['enabled'] === 'true');
                }
                unset($row);

                // Import replaces this mod's clips, so list the ones it would remove too.
                return ['rows' => array_values($rows), 'removed' => $removed];
            case 'preset':
                if (!in_array($value, self::presets(), true)) {
                    throw EditError::notFound('Unknown preset.');
                }

                return ['csv' => file_get_contents(__DIR__ . '/../../../resources/gestures/' . $value)];
            case 'import':
                $rows = self::parse($value);
                GestureVariantAdminDAO::importClips($rows);

                return ['count' => count($rows)];
            case 'remove':
                GestureVariantAdminDAO::removePack($value);

                return ['removed' => $value];
            case 'export':
                $stream = fopen('php://memory', 'w+');
                fputcsv($stream, self::HEADER, ',', '"', '');
                foreach (GestureVariantAdminDAO::clips() as $row) {
                    if ($row['mod'] === $value) {
                        $row['enabled'] = $row['enabled'] ? 'true' : 'false';
                        fputcsv($stream, array_values($row), ',', '"', '');
                    }
                }
                rewind($stream);

                return ['csv' => stream_get_contents($stream)];
            case 'patch':
                return ['zip' => base64_encode(self::patch(GestureVariantAdminDAO::clips()))];
            default:
                throw EditError::invalid('Unknown animation pack action.');
        }
    }

    /** Validate the entire file before taking the catalog lock. Never accept an arbitrary graph event. */
    public static function parse(string $csv): array
    {
        $lines = preg_split('/\r\n?|\n/', rtrim($csv, "\r\n"));
        $header = preg_replace('/^\xEF\xBB\xBF/', '', array_shift($lines));
        if (str_getcsv($header, ',', '"', '') !== self::HEADER || !$lines || count($lines) > 128) {
            throw EditError::invalid('Use the preset header and 1 to 128 animations per file.');
        }
        $rows = [];
        $mod = null;
        foreach ($lines as $index => $line) {
            $fields = str_getcsv($line, ',', '"', '');
            $row = count($fields) === count(self::HEADER) ? array_combine(self::HEADER, $fields) : null;
            $mod ??= $row['mod'] ?? null;
            if (!$row || !preg_match('/^[A-Za-z][A-Za-z0-9_]{0,57}$/D', $row['id']) || isset($rows[$row['id']])
                || !preg_match('/^[a-z][a-z0-9_]{0,47}$/D', $row['category'])
                || !preg_match("/^[A-Za-z0-9][A-Za-z0-9 _.,'()&-]{0,79}$/D", $row['name'])
                || !preg_match("/^[A-Za-z0-9][A-Za-z0-9 _.,'()&-]{0,99}$/D", $row['mod']) || $row['mod'] !== $mod
                || !in_array($row['gender'], ['any', 'male', 'female'], true)
                || !in_array($row['enabled'], ['true', 'false'], true)
                || !self::validClip($row['animation'])) {
                throw EditError::invalid('Invalid or duplicate animation on line ' . ($index + 2) . '. Use one mod per file.');
            }
            $rows[$row['id']] = $row;
        }

        return $rows;
    }

    /** Only relative, printable clip paths can enter the XML and its single-line index comments. */
    private static function validClip(string $clip): bool
    {
        return strlen($clip) <= 220 && !str_contains($clip, '--') && !str_contains($clip, '..')
            && preg_match('~^Animations\\\\(?:[A-Za-z0-9_()-][A-Za-z0-9_(). -]*\\\\)*[A-Za-z0-9_()-][A-Za-z0-9_(). -]*\.hkx$~D', $clip) === 1;
    }

    /** Bind the local event to the actual mapping. Display edits and switches need no new patch. */
    public static function token(array $row): string
    {
        return substr(hash('sha256', implode("\0", [$row['mod'], $row['id'], $row['animation'], $row['gender']])), 0, 32);
    }

    /** Filter by the current NPC's advertised local mappings again when the line is delivered. */
    public static function available(array $input): array
    {
        $tokens = $input['custom_gestures']['tokens'] ?? [];
        $gender = $input['custom_gestures']['gender'] ?? null;
        if (!is_array($tokens) || !$tokens || !array_is_list($tokens) || count($tokens) > 128) {
            return [];
        }
        foreach ($tokens as $token) {
            if (!is_string($token) || !preg_match('/^[0-9a-f]{32}$/D', $token)) {
                return [];
            }
        }
        $eligible = [];
        foreach (GestureVariantAdminDAO::clips() as $row) {
            $token = self::token($row);
            if ($row['enabled'] && ($row['gender'] === 'any' || $row['gender'] === $gender) && in_array($token, $tokens, true)) {
                $eligible[$row['category']][] = $token;
            }
        }

        return $eligible;
    }

    /** Include disabled mappings too so switches work without rebuilding the patch. */
    private static function patch(array $rows): string
    {
        if (!$rows) {
            throw EditError::invalid('Import an animation pack first.');
        }
        $xml = '<AnimationSet version="6" id="CHIMGestures">' . "\n";
        foreach ($rows as $row) {
            $token = self::token($row);
            $clip = $row['animation'];
            if (!self::validClip($clip)) {
                throw EditError::invalid('Invalid stored clip path.');
            }
            $check = match ($row['gender']) {
                'female' => '<Check kind="female"/>',
                'male' => '<Check kind="female" not="true"/>',
                'any' => '',
            };
            $xml .= '<!--CHIM ' . json_encode([$token, $row['gender'], $clip], JSON_THROW_ON_ERROR) . "-->\n";
            $xml .= "<Start event=\"CHIM_$token\" to=\"A$token\">$check</Start>\n";
            $xml .= "<Action id=\"A$token\" clip=\"$clip\"><Exit blend=\"0.2\"/></Action>\n";
        }
        if (!extension_loaded('zip')) {
            throw EditError::conflict('Enable the PHP zip extension to download a patch.');
        }
        $path = tempnam(sys_get_temp_dir(), 'gesture');
        if ($path === false) {
            throw new RuntimeException('Cannot allocate animation patch.');
        }
        try {
            $zip = new ZipArchive();
            if ($zip->open($path, ZipArchive::OVERWRITE) !== true
                || !$zip->addFromString('SKSE/Plugins/AnimationInjector/CHIMGestures/CHIM.xml', $xml . "</AnimationSet>\n")
                || !$zip->close()) {
                throw new RuntimeException('Cannot create animation patch.');
            }

            return file_get_contents($path);
        } finally {
            unlink($path);
        }
    }
}

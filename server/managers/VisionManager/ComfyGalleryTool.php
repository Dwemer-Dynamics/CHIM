<?php

/** Runs the Skyrim character conversion workflow on the local ComfyUI server. */
declare(strict_types=1);

namespace Chim\Managers\VisionManager;

use Closure;
use CURLStringFile;
use InvalidArgumentException;
use JsonException;
use RuntimeException;

final class ComfyGalleryTool
{
    private const BASE_URL = 'http://localhost:8188';
    private const WORKFLOW = __DIR__ . '/../../tools/comfyui-workflow/SkyrimCharacterConversionKlein9B.json';

    /** @param ?Closure(string, string, string|array|null, int, int): string $transport Test transport, or null for local HTTP. */
    public function __construct(private readonly ?Closure $transport = null)
    {
    }

    /** Uploads the source, submits the workflow and retrieves its saved image.
     * A $style replaces the workflow's own prompt text (Auto NPC Portraits).
     * @return array{bytes: string, prompt: string}
     */
    public function run(string $source, string $mime, string $hint, string $traits, ?string $style = null): array
    {
        $extension = match ($mime) {
            'image/jpeg' => 'jpg',
            'image/png' => 'png',
            'image/webp' => 'webp',
            default => throw new RuntimeException('ComfyUI requires a JPEG, PNG or WebP picture.'),
        };
        if (!is_readable(self::WORKFLOW)) {
            throw new RuntimeException('The ComfyUI workflow file is missing or unreadable.');
        }
        $contents = file_get_contents(self::WORKFLOW);
        if ($contents === false) {
            throw new RuntimeException('The ComfyUI workflow file could not be read.');
        }
        $workflow = $this->decode($contents);
        if (($workflow['76']['class_type'] ?? null) !== 'LoadImage'
            || ($workflow['75:74']['class_type'] ?? null) !== 'CLIPTextEncode'
            || !is_string($workflow['75:74']['inputs']['text'] ?? null)
            || ($workflow['9']['class_type'] ?? null) !== 'SaveImage') {
            throw new RuntimeException('The ComfyUI workflow is missing the expected image, prompt or output node.');
        }

        $deadline = microtime(true) + GalleryTools::TIMEOUT_SECONDS;
        $name = 'chim-' . bin2hex(random_bytes(16)) . '.' . $extension;
        $upload = $this->decode($this->request('POST', '/upload/image', [
            'image' => new CURLStringFile($source, $name, $mime),
            'type' => 'input',
            'overwrite' => 'false',
        ], 1048576, $deadline));
        if (!is_string($upload['name'] ?? null) || $upload['name'] !== $name
            || !is_string($upload['subfolder'] ?? '') || ($upload['type'] ?? 'input') !== 'input') {
            throw new RuntimeException('ComfyUI returned an invalid uploaded image.');
        }
        $subfolder = $upload['subfolder'] ?? '';
        $workflow['76']['inputs']['image'] = ($subfolder !== '' ? $subfolder . '/' : '') . $name;
        $prompt = trim(($style ?? $workflow['75:74']['inputs']['text']) . $traits . ($hint !== '' ? "\nNotes from the player: " . $hint : ''));
        $workflow['75:74']['inputs']['text'] = $prompt;
        $workflow['9']['inputs']['filename_prefix'] = 'chim-' . bin2hex(random_bytes(16));
        $submitted = $this->decode($this->request('POST', '/prompt', json_encode([
            'prompt' => $workflow,
            'client_id' => bin2hex(random_bytes(16)),
        ], JSON_THROW_ON_ERROR), 1048576, $deadline));
        $id = $submitted['prompt_id'] ?? null;
        if (!is_string($id) || preg_match('/\A[a-zA-Z0-9_-]{1,128}\z/', $id) !== 1) {
            throw new RuntimeException('ComfyUI did not accept the workflow.');
        }

        while (microtime(true) < $deadline) {
            $history = $this->decode($this->request('GET', '/history/' . rawurlencode($id), null, 4194304, $deadline));
            $entry = $history[$id] ?? null;
            if (is_array($entry)) {
                if (($entry['status']['status_str'] ?? null) === 'error') {
                    throw new RuntimeException('ComfyUI failed to execute the workflow; check its console for details.');
                }
                $image = $entry['outputs']['9']['images'][0] ?? null;
                if (is_array($image)) {
                    if (!is_string($image['filename'] ?? null) || $image['filename'] === ''
                        || !is_string($image['subfolder'] ?? null) || ($image['type'] ?? null) !== 'output') {
                        throw new RuntimeException('ComfyUI returned an invalid output image.');
                    }
                    $query = http_build_query([
                        'filename' => $image['filename'], 'subfolder' => $image['subfolder'], 'type' => 'output',
                    ], '', '&', PHP_QUERY_RFC3986);
                    $bytes = $this->request('GET', '/view?' . $query, null, Gallery::MAX_IMAGE_BYTES, $deadline);
                    try {
                        $mime = Gallery::inspect($bytes)['mime'];
                    } catch (InvalidArgumentException $error) {
                        throw new RuntimeException('ComfyUI returned an invalid output image.', 0, $error);
                    }
                    if ($mime === 'video/mp4') {
                        throw new RuntimeException('ComfyUI returned a video instead of an image.');
                    }

                    return ['bytes' => $bytes, 'prompt' => $prompt];
                }
                if (($entry['status']['completed'] ?? false) === true) {
                    throw new RuntimeException('ComfyUI completed without an output image.');
                }
            }
            usleep(500000);
        }
        throw new RuntimeException('ComfyUI did not finish in time; the workflow may still be running.');
    }

    /** Sends bounded HTTP requests only to the fixed local ComfyUI endpoint. */
    private function request(string $method, string $path, string|array|null $body, int $maxBytes, float $deadline): string
    {
        $timeout = (int) ceil($deadline - microtime(true));
        if ($timeout <= 0) {
            throw new RuntimeException('ComfyUI did not finish in time; the workflow may still be running.');
        }
        if ($this->transport !== null) {
            return ($this->transport)($method, $path, $body, $maxBytes, $timeout);
        }
        $received = '';
        $curl = curl_init(self::BASE_URL . $path);
        if ($curl === false) {
            throw new RuntimeException('The ComfyUI request could not be prepared.');
        }
        $options = [
            CURLOPT_CUSTOMREQUEST => $method,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_NOPROXY => '*',
            CURLOPT_CONNECTTIMEOUT => min(5, $timeout),
            CURLOPT_TIMEOUT => $timeout,
            CURLOPT_WRITEFUNCTION => static function ($handle, string $chunk) use (&$received, $maxBytes): int {
                if (strlen($received) + strlen($chunk) > $maxBytes) {
                    return 0;
                }
                $received .= $chunk;
                return strlen($chunk);
            },
        ];
        if ($body !== null) {
            $options[CURLOPT_POSTFIELDS] = $body;
            if (is_string($body)) {
                $options[CURLOPT_HTTPHEADER] = ['Content-Type: application/json'];
            }
        }
        if (!curl_setopt_array($curl, $options)) {
            throw new RuntimeException('The ComfyUI request could not be prepared.');
        }
        $ok = curl_exec($curl);
        $status = (int) curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
        if ($ok === false || $status < 200 || $status >= 300) {
            throw new RuntimeException('ComfyUI request failed (HTTP ' . $status . ', curl ' . curl_errno($curl) . '). Check that localhost:8188 is running and the workflow models are installed.');
        }

        return $received;
    }

    /** Decodes a ComfyUI response or workflow and reports invalid JSON. */
    private function decode(string $body): array
    {
        try {
            $value = json_decode($body, true, 64, JSON_THROW_ON_ERROR);
        } catch (JsonException $error) {
            throw new RuntimeException('ComfyUI or the workflow returned invalid JSON.', 0, $error);
        }
        if (!is_array($value)) {
            throw new RuntimeException('ComfyUI or the workflow returned invalid JSON.');
        }

        return $value;
    }
}

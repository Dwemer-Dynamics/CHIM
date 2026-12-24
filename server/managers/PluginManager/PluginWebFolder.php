<?php

/**
 * Serves one plugin's web folder at /ui/plugin/<id>/web/: static files with their own type, and PHP files
 * run as the plugin's own pages.
 *
 * Every request path is checked before a file is touched: plain segments only (no "..", hidden names, empty
 * segments or backslashes), then realpath() must lie inside the web folder, so neither the path nor a symbolic link
 * can reach a file outside it. A folder serves its index.php, index.html or index.htm.
 */
declare(strict_types=1);

namespace Chim\Managers\PluginManager;

use Chim\Managers\PluginManager\Api\PluginContext;
use Chim\Managers\PluginManager\Api\PluginWebRequest;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Throwable;

final class PluginWebFolder
{
    // What a folder serves, in order of preference.
    private const INDEX_FILES = ['index.php', 'index.html', 'index.htm'];
    private const SEGMENTS_PATTERN = '#^[A-Za-z0-9_-][A-Za-z0-9._-]*(?:/[A-Za-z0-9_-][A-Za-z0-9._-]*)*$#D';
    // Static file types; anything else is sent as application/octet-stream.
    private const TYPES = [
        'html' => 'text/html; charset=utf-8',
        'htm' => 'text/html; charset=utf-8',
        'css' => 'text/css; charset=utf-8',
        'js' => 'application/javascript; charset=utf-8',
        'mjs' => 'application/javascript; charset=utf-8',
        'json' => 'application/json; charset=utf-8',
        'map' => 'application/json; charset=utf-8',
        'xml' => 'application/xml; charset=utf-8',
        'txt' => 'text/plain; charset=utf-8',
        'csv' => 'text/csv; charset=utf-8',
        'png' => 'image/png',
        'jpg' => 'image/jpeg',
        'jpeg' => 'image/jpeg',
        'gif' => 'image/gif',
        'webp' => 'image/webp',
        'svg' => 'image/svg+xml',
        'ico' => 'image/x-icon',
        'woff' => 'font/woff',
        'woff2' => 'font/woff2',
        'ttf' => 'font/ttf',
        'otf' => 'font/otf',
        'mp3' => 'audio/mpeg',
        'ogg' => 'audio/ogg',
        'wav' => 'audio/wav',
        'mp4' => 'video/mp4',
        'webm' => 'video/webm',
        'wasm' => 'application/wasm',
    ];

    /**
     * Keeps the web folder's real path.
     */
    private function __construct(private readonly string $root)
    {
    }

    /**
     * Opens the web folder of a plugin, or returns null when it declares none or the folder is gone.
     *
     * @param ?string $web The manifest's "web" folder, relative to $pluginDirectory.
     */
    public static function open(string $pluginDirectory, ?string $web): ?self
    {
        if ($web === null || preg_match(self::SEGMENTS_PATTERN, $web) !== 1) {
            return null;
        }
        $pluginRoot = realpath($pluginDirectory);
        $root = $pluginRoot === false ? false : realpath($pluginRoot . DIRECTORY_SEPARATOR . $web);
        if ($root === false || !is_dir($root) || !str_starts_with($root, $pluginRoot . DIRECTORY_SEPARATOR)) {
            return null;
        }

        return new self($root);
    }

    /**
     * Finds the file a request path names: a file, or the index file of a folder.
     *
     * Returns ['file' => absolute path, 'path' => path below the folder], ['folder' => true] for a folder asked
     * without its closing slash (the caller redirects, so relative links in its index work), or null for 404.
     *
     * @return array{file: string, path: string}|array{folder: true}|null
     */
    public function resolve(string $path): ?array
    {
        $trimmed = trim($path, '/');
        if ($trimmed !== '' && preg_match(self::SEGMENTS_PATTERN, $trimmed) !== 1) {
            return null;
        }
        $target = $trimmed === '' ? $this->root : realpath($this->root . DIRECTORY_SEPARATOR . $trimmed);
        if ($target === false || ($target !== $this->root && !str_starts_with($target, $this->root . DIRECTORY_SEPARATOR))) {
            return null;
        }
        if (is_file($target)) {
            return str_ends_with($path, '/') ? null : ['file' => $target, 'path' => $trimmed];
        }
        if (!is_dir($target)) {
            return null;
        }
        if ($trimmed !== '' && !str_ends_with($path, '/')) {
            return ['folder' => true];
        }
        foreach (self::INDEX_FILES as $index) {
            $file = realpath($target . DIRECTORY_SEPARATOR . $index);
            if ($file !== false && is_file($file) && str_starts_with($file, $this->root . DIRECTORY_SEPARATOR)) {
                return ['file' => $file, 'path' => ltrim($trimmed . '/' . $index, '/')];
            }
        }

        return null;
    }

    /**
     * Tells whether chim runs the file as PHP rather than sending it.
     */
    public static function isPhp(string $file): bool
    {
        return strtolower(pathinfo($file, PATHINFO_EXTENSION)) === 'php';
    }

    /**
     * Sends a static file with its type and an ETag of its SHA-256; GET and HEAD only.
     */
    public function sendFile(string $file, ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
    {
        if (!in_array($request->getMethod(), ['GET', 'HEAD'], true)) {
            return $response->withStatus(405)->withHeader('Allow', 'GET, HEAD');
        }
        $etag = '"' . hash_file('sha256', $file) . '"';
        $type = self::TYPES[strtolower(pathinfo($file, PATHINFO_EXTENSION))] ?? 'application/octet-stream';
        $response = $response->withHeader('ETag', $etag)->withHeader('Cache-Control', 'no-cache')
            ->withHeader('X-Content-Type-Options', 'nosniff')->withHeader('Content-Type', $type);
        if (in_array($etag, array_map('trim', explode(',', $request->getHeaderLine('If-None-Match'))), true)) {
            return $response->withStatus(304);
        }
        $contents = file_get_contents($file);
        if ($contents === false) {
            return $response->withStatus(404);
        }
        $response->getBody()->write($contents);

        return $response;
    }

    /**
     * Runs a PHP file of the web folder and turns what it did into a response.
     *
     * The file sees $web and $context and runs in its own folder, as a web server would run it. A returned PSR-7
     * response is used as it is. Otherwise its output becomes the body, and the status and headers it set with
     * http_response_code() and header() move onto the response, so a redirect or JSON answer works as usual.
     * Exceptions reach the caller, which reports them as failures of the plugin.
     */
    public function runPhp(
        string $file,
        PluginWebRequest $web,
        PluginContext $context,
        ResponseInterface $response
    ): ResponseInterface {
        $previousFolder = getcwd();
        $bufferLevel = ob_get_level();
        header_remove();
        http_response_code(200);
        chdir(dirname($file));
        ob_start();
        try {
            $result = (static function (string $__file, PluginWebRequest $web, PluginContext $context): mixed {
                return require $__file;
            })($file, $web, $context);
            $output = (string) ob_get_clean();
        } catch (Throwable $exception) {
            while (ob_get_level() > $bufferLevel) {
                ob_end_clean();
            }
            header_remove();
            throw $exception;
        } finally {
            if ($previousFolder !== false) {
                chdir($previousFolder);
            }
        }
        if ($result instanceof ResponseInterface) {
            header_remove();
            return $result;
        }

        // Under the CLI (tests) headers_list() is empty and http_response_code() is false.
        $status = http_response_code();
        foreach (headers_list() as $line) {
            [$name, $value] = array_map('trim', explode(':', $line, 2)) + [1 => ''];
            if ($name !== '' && strcasecmp($name, 'X-Powered-By') !== 0) {
                $response = $response->withAddedHeader($name, $value);
            }
        }
        header_remove();
        $response->getBody()->write($output);

        return $response->withStatus(is_int($status) ? $status : 200);
    }
}

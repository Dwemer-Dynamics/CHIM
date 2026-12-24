<?php

/**
 * What a PHP file in a plugin's web folder gets about itself and the request.
 *
 * chim runs the file at /ui/plugin/<id>/web/<path> with this object as $web and its PluginContext as $context, the
 * same context the plugin's routes use. The file may echo HTML, call header() and http_response_code(), read
 * $_GET and $_POST, or return a PSR-7 response.
 *
 * @api
 */
declare(strict_types=1);

namespace Chim\Managers\PluginManager\Api;

use Closure;
use Psr\Http\Message\ServerRequestInterface;

final class PluginWebRequest
{
    /**
     * Keeps the request and the plugin's URLs; $navBar draws chim's top bar when the page asks for it.
     *
     * @param string $path The path below the web folder, such as "index.php" or "admin/save.php".
     * @param array{title: string, url: string, frame: string, icon: string}|null $page The manifest page when this URL is it.
     * @param Closure(): string $navBar
     */
    public function __construct(
        public readonly string $pluginId,
        public readonly string $pluginName,
        public readonly string $version,
        public readonly string $path,
        public readonly ?array $page,
        public readonly ServerRequestInterface $request,
        public readonly string $baseUrl,
        public readonly string $apiBase,
        public readonly string $assetsBase,
        public readonly string $uiBase,
        private readonly PluginContext $context,
        private readonly Closure $navBar,
    ) {
    }

    /**
     * Returns the plugin's context: settings, globalStore(), saveStore(), database(), core(), game(), llm() and the rest.
     */
    public function context(): PluginContext
    {
        return $this->context;
    }

    /**
     * Returns the request method, such as GET or POST.
     */
    public function method(): string
    {
        return $this->request->getMethod();
    }

    /**
     * Returns chim's top bar as HTML, with the stylesheet and script it needs, for a page with the frame "none".
     *
     * Echo it first inside <body>. It only styles its own elements, so the rest of the page keeps its own look.
     */
    public function navBar(): string
    {
        return ($this->navBar)();
    }

    /**
     * Returns the plugin's id, name, installed version and base URLs, for a page script (json_encode it).
     *
     * @return array{id: string, name: string, version: string, base: string, api_base: string, assets_base: string, ui_base: string}
     */
    public function urls(): array
    {
        return [
            'id' => $this->pluginId,
            'name' => $this->pluginName,
            'version' => $this->version,
            'base' => $this->baseUrl,
            'api_base' => $this->apiBase,
            'assets_base' => $this->assetsBase,
            'ui_base' => $this->uiBase,
        ];
    }
}

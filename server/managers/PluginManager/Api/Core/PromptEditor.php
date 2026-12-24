<?php

/**
 * core()->prompts(): reads and changes the user's additions to chim's prompt templates.
 *
 * An addition is the text the Prompts Manager lets the user add to an editable template; it goes through the same
 * store and checks (at most 4,000 characters, only the {{npc}} and {{player}} placeholders the template allows).
 * Uninstalling the plugin puts back the addition from before its first change, unless someone changed it since.
 *
 * @api
 */
declare(strict_types=1);

namespace Chim\Managers\PluginManager\Api\Core;

use Chim\Core\DbManager\Database;
use Chim\Lib\Logger;
use Chim\Managers\PluginManager\PluginChanges;
use Chim\Managers\PromptManager\PromptTemplateCatalog;
use Chim\Managers\PromptManager\PromptTemplateOverrides;
use InvalidArgumentException;

final class PromptEditor
{
    private const MAX_REASON_LENGTH = 200;
    // core_plugin_change.kind of a prompt addition change; the target is the template id.
    private const CHANGE_KIND = 'prompt';

    /**
     * Keeps the plugin the changes are made for.
     *
     * @internal Built by core(); plugins never create it.
     */
    public function __construct(private readonly string $pluginId)
    {
    }

    /**
     * Returns one template as the Prompts Manager shows it, with its addition: revision, addition (null for none) and
     * state.
     *
     * @return array{template: array<string, mixed>, override: array<string, mixed>|null}
     * @throws InvalidArgumentException When no template has this id.
     */
    public function get(string $templateId): array
    {
        Database::boot();
        $catalog = new PromptTemplateCatalog();
        $template = $catalog->detail($templateId) ?? throw new InvalidArgumentException("No prompt template has id '{$templateId}'.");

        return ['template' => $template, 'override' => $template['editable'] ? (new PromptTemplateOverrides($catalog))->read($templateId) : null];
    }

    /**
     * Sets the addition of one editable template; '' or null removes it. Returns the addition now stored.
     *
     * @throws InvalidArgumentException When the template is not editable, the text is refused, or the reason is empty or
     *         too long.
     */
    public function setAddition(string $templateId, ?string $addition, string $reason): ?string
    {
        $reason = trim($reason);
        if ($reason === '' || mb_strlen($reason) > self::MAX_REASON_LENGTH) {
            throw new InvalidArgumentException('Give a reason of 1 to ' . self::MAX_REASON_LENGTH . ' characters.');
        }
        $before = $this->get($templateId)['override'] ?? throw new InvalidArgumentException("Prompt template '{$templateId}' is not editable.");
        $stored = self::write($templateId, $addition === null || trim($addition) === '' ? null : $addition, $before['revision']);
        if ($stored !== $before['addition']) {
            PluginChanges::record($this->pluginId, self::CHANGE_KIND, $templateId, $before['addition'], $stored);
            Logger::log(Logger::INFO, 'Plugin:' . $this->pluginId, "Prompt template {$templateId} addition " . ($stored === null ? 'removed' : 'set') . ": {$reason}");
        }

        return $stored;
    }

    /**
     * Puts back the prompt additions a plugin changed, each that still holds the plugin's text, and forgets the changes.
     *
     * @internal Run by PluginManager::uninstall().
     */
    public static function undoAll(string $pluginId): void
    {
        PluginChanges::undoAll($pluginId, self::CHANGE_KIND,
            static fn (string $templateId): ?string => (new PromptTemplateOverrides())->read($templateId)['addition'],
            static function (string $templateId, mixed $addition): void {
                self::write($templateId, is_string($addition) ? $addition : null, (new PromptTemplateOverrides())->read($templateId)['revision']);
            });
    }

    /**
     * Saves or removes an addition at the given revision and returns the addition now stored.
     *
     * @throws InvalidArgumentException When the text is refused or the addition changed meanwhile.
     */
    private static function write(string $templateId, ?string $addition, int $revision): ?string
    {
        $catalog = new PromptTemplateCatalog();
        $overrides = new PromptTemplateOverrides($catalog);
        if ($addition === null) {
            $written = $overrides->reset($templateId, $revision);
        } else {
            [$text, $error] = PromptTemplateOverrides::validate($addition, $catalog->detail($templateId)['placeholders'] ?? []);
            if ($text === null) {
                throw new InvalidArgumentException(PromptTemplateOverrides::INVALID[$error]);
            }
            $written = $overrides->save($templateId, $text, $revision);
        }
        if ($written === null) {
            throw new InvalidArgumentException("The addition of prompt template '{$templateId}' changed meanwhile, or it cannot be edited.");
        }

        return $overrides->read($templateId)['addition'];
    }
}

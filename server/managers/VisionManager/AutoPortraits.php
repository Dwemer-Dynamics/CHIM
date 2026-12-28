<?php

/**
 * Auto NPC Portraits: the settings, art styles and status of the styled NPC portraits AutoPortraitsWorker makes.
 *
 * A styled portrait is a gallery tool's copy of the headshot the game took of an NPC (source portrait). It never
 * replaces core_npc.portrait_image_id: core_npc_styled_portrait links it to that headshot, and the NPC card shows
 * it only while the NPC still shows the headshot (gallery/file ?npc_portrait=1). A portrait the player chose or
 * uploaded therefore always wins, and appearance descriptions keep reading the headshot.
 */
declare(strict_types=1);

namespace Chim\Managers\VisionManager;

use Chim\Core\DbManager\Dao\SoulgazeImageDAO;
use Chim\Core\Entities\System\IttConnector;
use Chim\Managers\CharacterManager\NpcVision;
use Chim\Managers\ConfigManager\ConfigManager;

final class AutoPortraits
{
    public const MODE_OFF = 'off';
    public const MODE_FAVORITES = 'favorites';
    public const NO_TOOL = 'none';
    public const AUTO_TOOL = 'auto';
    public const CUSTOM = 'custom';

    /** Art style id => instruction. Each describes the look only; GUARD adds framing and modesty. */
    public const STYLES = [
        'painted_fantasy' => 'Repaint this character as a classic painted fantasy portrait: rich oil-painting brushwork, warm '
            . 'candlelit tones and a softly blurred, muted background.',
        'fantasy_cartoon' => 'Redraw this character as a fantasy cartoon hero in a polished animated-film style: clean bold '
            . 'outlines, expressive features, smooth cel shading and bright but natural colours.',
        'semi_realistic' => 'Convert this character to a semi-realistic style, like a high-quality CGI render with natural '
            . 'lighting.',
        'ink_watercolour' => 'Redraw this character as an ink and watercolour illustration: confident ink linework, soft '
            . 'transparent washes and a plain paper-toned background.',
    ];

    /** Vision connector driver => the gallery tool of the same provider, for the automatic tool choice. */
    private const TOOL_FOR_VISION_DRIVER = [
        'openrouter' => 'reimagine_openrouter',
        'openai' => 'reimagine_gpt',
        'local' => 'reimagine_comfy',
        'llamacpp' => 'reimagine_comfy',
    ];

    /** Added to every style, a custom one included, so portraits stay recognisable and tasteful by default. */
    private const GUARD = 'Make it a tasteful head-and-shoulders portrait of the same character: keep their face, skin tone, '
        . 'hair, eye colour, clothing and armour, fully clothed and non-sexualised, with no text, logos or game interface.';

    public function __construct(private readonly ConfigManager $config = new ConfigManager())
    {
    }

    /** The configured mode: off, favorites or all. */
    public function mode(): string
    {
        return (string) $this->config->get(ConfigManager::VISION_AUTO_PORTRAIT_MODE);
    }

    /** The gallery tool id to use, or none; auto follows the default vision connector's provider. */
    public function tool(): string
    {
        $tool = (string) $this->config->get(ConfigManager::VISION_AUTO_PORTRAIT_TOOL);
        if ($tool !== self::AUTO_TOOL) {
            return $tool;
        }
        $connectorId = NpcVision::connectorFor(null)['connector_id'];
        $driver = $connectorId === null ? null : (IttConnector::findById($connectorId)?->settings()['driver'] ?? null);

        return self::TOOL_FOR_VISION_DRIVER[$driver] ?? self::NO_TOOL;
    }

    /** Most portraits per real hour. */
    public function perHour(): int
    {
        return (int) $this->config->get(ConfigManager::VISION_AUTO_PORTRAIT_PER_HOUR);
    }

    /** True when only favourite NPCs get a portrait. */
    public function favoritesOnly(): bool
    {
        return $this->mode() === self::MODE_FAVORITES;
    }

    /** The configured art style id; a blank custom prompt falls back to the default style. */
    public function style(): string
    {
        $style = (string) $this->config->get(ConfigManager::VISION_AUTO_PORTRAIT_STYLE);
        if ($style === self::CUSTOM && $this->customPrompt() !== '') {
            return self::CUSTOM;
        }

        return isset(self::STYLES[$style]) ? $style : array_key_first(self::STYLES);
    }

    /** The full instruction sent to the image tool: the style, then the guard. */
    public function prompt(): string
    {
        $style = $this->style();

        return ($style === self::CUSTOM ? $this->customPrompt() : self::STYLES[$style]) . ' ' . self::GUARD;
    }

    /**
     * What the settings page shows next to the mode: how many NPCs are waiting and how many were styled.
     *
     * @return array{mode: string, tool_setting: string, tool: string, tool_available: bool, per_hour: int, waiting: int, waiting_all: int, styled: int}
     */
    public function status(): array
    {
        $tool = $this->tool();

        return [
            'mode' => $this->mode(),
            'tool_setting' => (string) $this->config->get(ConfigManager::VISION_AUTO_PORTRAIT_TOOL),
            'tool' => $tool,
            'tool_available' => (GalleryTools::availability()[$tool] ?? false) === true,
            'per_hour' => $this->perHour(),
            'waiting' => $this->mode() === self::MODE_OFF ? 0 : SoulgazeImageDAO::countAutoPortraitCandidates($this->favoritesOnly()),
            'waiting_all' => SoulgazeImageDAO::countAutoPortraitCandidates(false),
            'styled' => SoulgazeImageDAO::countStyledPortraits(),
        ];
    }

    private function customPrompt(): string
    {
        return trim((string) $this->config->get(ConfigManager::VISION_AUTO_PORTRAIT_CUSTOM_PROMPT));
    }
}

<?php

/**
 * Links an NPC profile (character_id) to one actor reference placed in the game.
 *
 * The reference is identified by its plugin and local FormID (refid), and
 * belongs to exactly one NPC. The base NPC record (base_plugin, base_formid)
 * is kept for information only and is empty when it has no stable identity.
 *
 * An actor created while the game runs (FF FormID) has no plugin: it is
 * stored with plugin '' and the full rid as refid, which is why plugin has no
 * foreign key to core_game_files. Its nearest plugin base record is kept in
 * template_plugin and template_formid. The game reuses such FormIDs: when
 * another actor takes one over, the link moves to the new NPC and remembers
 * the previous owner (replaced_character_id, replaced_name) for information.
 * Links are runtime state: loading a save never rewinds them, and npc.add
 * corrects them when the actors appear.
 */
declare(strict_types=1);

namespace Chim\Core\Entities\Base;

use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
#[ORM\Table(name: 'core_npc_actor')]
#[ORM\Index(name: 'core_npc_actor_character_idx', columns: ['character_id'])]
class AbstractNpcActor
{
    #[ORM\Column(name: 'character_id', type: 'integer')]
    protected int $characterId;

    #[ORM\Id]
    #[ORM\Column(name: 'refid', type: 'string', length: 16)]
    protected string $refId;

    #[ORM\Id]
    #[ORM\Column(name: 'plugin', type: 'string', length: 255)]
    protected string $plugin;

    #[ORM\Column(type: 'text', nullable: true)]
    protected ?string $name = null;

    #[ORM\Column(type: 'text', nullable: true)]
    protected ?string $gender = null;

    #[ORM\Column(type: 'text', nullable: true)]
    protected ?string $race = null;

    #[ORM\Column(name: 'actor_class', type: 'text', nullable: true)]
    protected ?string $actorClass = null;

    #[ORM\Column(name: 'base_plugin', type: 'text', nullable: true)]
    protected ?string $basePlugin = null;

    #[ORM\Column(name: 'base_formid', type: 'string', length: 16, nullable: true)]
    protected ?string $baseFormid = null;

    #[ORM\Column(name: 'template_plugin', type: 'text', nullable: true)]
    protected ?string $templatePlugin = null;

    #[ORM\Column(name: 'template_formid', type: 'string', length: 16, nullable: true)]
    protected ?string $templateFormid = null;

    #[ORM\Column(name: 'replaced_character_id', type: 'integer', nullable: true)]
    protected ?int $replacedCharacterId = null;

    #[ORM\Column(name: 'replaced_name', type: 'text', nullable: true)]
    protected ?string $replacedName = null;

    #[ORM\Column(name: 'is_essential', type: 'boolean', nullable: true)]
    protected ?bool $essential = null;

    #[ORM\Column(name: 'is_vampire', type: 'boolean', nullable: true)]
    protected ?bool $vampire = null;

    /**
     * Returns the stable NPC profile ID.
     */
    public function getCharacterId(): int
    {
        return $this->characterId;
    }

    /**
     * Returns the actor reference's FormID local to its plugin.
     */
    public function getRefId(): string
    {
        return $this->refId;
    }

    /**
     * Returns the canonical name of the plugin that defines the actor.
     */
    public function getPlugin(): string
    {
        return $this->plugin;
    }

    /**
     * Returns the actor's name as stored, for display and logs only.
     */
    public function getName(): ?string
    {
        return $this->name;
    }

    /**
     * Returns the stored gender, when known.
     */
    public function getGender(): ?string
    {
        return $this->gender;
    }

    /**
     * Returns the stored race, when known.
     */
    public function getRace(): ?string
    {
        return $this->race;
    }

    /**
     * Returns whether the game marked the actor essential when it last registered it, or null when it never said.
     */
    public function isEssential(): ?bool
    {
        return $this->essential;
    }

    /**
     * Returns whether the game reported the actor as a vampire at its last registration, or null when it never said.
     */
    public function isVampire(): ?bool
    {
        return $this->vampire;
    }

    /**
     * Returns the actor's class, when known.
     */
    public function getActorClass(): ?string
    {
        return $this->actorClass;
    }

    /**
     * Returns the canonical name of the plugin that defines the base NPC record, when known.
     */
    public function getBasePlugin(): ?string
    {
        return $this->basePlugin;
    }

    /**
     * Returns the base NPC record's FormID local to its plugin, when known.
     */
    public function getBaseFormid(): ?string
    {
        return $this->baseFormid;
    }

    /**
     * Returns a runtime actor's nearest base record plugin, when known.
     */
    public function getTemplatePlugin(): ?string
    {
        return $this->templatePlugin;
    }

    /**
     * Returns that template record's FormID local to its plugin, when known.
     */
    public function getTemplateFormid(): ?string
    {
        return $this->templateFormid;
    }

    /**
     * Returns the NPC that held this runtime FormID before the game reused it, when it was reused.
     */
    public function getReplacedCharacterId(): ?int
    {
        return $this->replacedCharacterId;
    }

    /**
     * Returns the previous owner's name, restored with it when a load undoes the reuse.
     */
    public function getReplacedName(): ?string
    {
        return $this->replacedName;
    }
}

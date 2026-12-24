<?php

/**
 * One chat mode the user named: the LLM connector NPC replies use while it is the selected llm.conversation_mode.
 *
 * mode_key is what llm.conversation_mode stores; "standard" is Standard, which cannot be deleted and which every
 * other mode falls back to. position orders the list, icon and color are how the game and the UI show it, and
 * in_rotation says whether Rotate may pick it. The table's checks and trigger keep the key
 * form, at most 8 modes, and Standard.
 */
declare(strict_types=1);

namespace Chim\Core\Entities\Base;

use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
#[ORM\Table(name: 'core_chat_mode')]
class AbstractChatMode
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column(type: 'integer')]
    private ?int $id = null;

    #[ORM\Column(name: 'mode_key', type: 'text', unique: true)]
    private string $modeKey;

    #[ORM\Column(type: 'text')]
    private string $name;

    #[ORM\Column(name: 'connector_id', type: 'integer', nullable: true)]
    private ?int $connectorId = null;

    #[ORM\Column(type: 'integer', options: ['default' => 0])]
    private int $position = 0;

    #[ORM\Column(type: 'text', options: ['default' => 'chat'])]
    private string $icon = 'chat';

    #[ORM\Column(type: 'text', options: ['default' => ''])]
    private string $color = '';

    #[ORM\Column(name: 'in_rotation', type: 'boolean', options: ['default' => true])]
    private bool $inRotation = true;

    #[ORM\Column(name: 'is_standard', type: 'boolean', options: ['default' => false])]
    private bool $isStandard = false;

    /**
     * Creates a chat mode with its key and name.
     */
    public function __construct(string $modeKey, string $name)
    {
        $this->modeKey = $modeKey;
        $this->name = $name;
    }
}

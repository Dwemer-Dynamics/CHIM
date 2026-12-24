<?php

/**
 * Tests that the companion comment wording is offered in the Prompts Manager with its length rules kept read-only.
 */
declare(strict_types=1);

namespace Chim\Tests\PromptManager;

use Chim\Managers\PromptManager\PromptTemplateCatalog;
use Chim\Managers\PromptManager\PromptWording;
use PHPUnit\Framework\TestCase;

final class OwnedCommentPromptsTest extends TestCase
{
    public function testCompanionCommentIsEditableWithItsRulesProtected(): void
    {
        $entry = (new PromptTemplateCatalog())->detail('companion_comment');

        self::assertNotNull($entry);
        self::assertTrue($entry['editable']);
        self::assertSame(PromptWording::COMPANION_COMMENT, $entry['source']);
        self::assertSame(PromptWording::OWNED_RULES['companion_comment'], $entry['protected_format']);
        // Without a database the shipped wording is used.
        self::assertSame(PromptWording::COMPANION_COMMENT, PromptWording::owned('companion_comment'));
    }
}

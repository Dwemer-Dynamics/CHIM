<?php

/**
 * Defines the strict JSON a model returns when it resolves an NPC's free-text intent into one action.
 */
declare(strict_types=1);

namespace Chim\Drivers\Llm\Response;

use Chim\Drivers\Llm\ResponseParser;
use Chim\Drivers\Llm\Exception\ResponseParseException;
use InvalidArgumentException;

final class ActionResolutionParser extends ResponseParser
{
    /** The action the model writes when the intent matches none of the offered actions. */
    public const NONE = 'none';

    /**
     * Actions whose reply may contain only the declared resolution fields.
     *
     * @var list<string>
     */
    private readonly array $noExtraFieldsActions;

    /**
     * Accepts only the given action names, plus NONE.
     *
     * $noExtraFieldsAction names one action, or several, that cannot carry a field outside the
     * declared resolution schema. A string keeps the existing one-action callers. Null keeps
     * unknown fields discarded for every action.
     *
     * @param list<string> $actionNames
     * @param string|list<string>|null $noExtraFieldsAction
     * @param bool $withRequest Ask first for "request", the exact words of the line that ask for or say the action. The
     *     agreed-mode chat prompt (ActionResolver::resolve() with agreed) checks them against the line.
     */
    public function __construct(
        private readonly array $actionNames,
        string|array|null $noExtraFieldsAction = null,
        private readonly bool $withRequest = false,
    ) {
        if ($actionNames === []) {
            throw new InvalidArgumentException('An action resolution needs at least one action.');
        }
        if (is_string($noExtraFieldsAction)) {
            $strict = [$noExtraFieldsAction];
        } elseif (is_array($noExtraFieldsAction)) {
            $strict = [];
            foreach ($noExtraFieldsAction as $name) {
                if (!is_string($name) || $name === '') {
                    throw new InvalidArgumentException('A strict action must be named by a non-empty string.');
                }
                $strict[] = $name;
            }
        } else {
            $strict = [];
        }
        $this->noExtraFieldsActions = $strict;
        parent::__construct();
    }

    protected function keepUnknownFields(): bool
    {
        return $this->noExtraFieldsActions !== [] || in_array('attack', $this->actionNames, true);
    }

    public function finish(): array
    {
        $fields = parent::finish();
        // Some chat connectors return a single attack target under arguments.
        // Keep the frozen actor lookup and player confirmation in the usual action path.
        if ($fields['action'] === 'attack' && array_key_exists('arguments', $fields)) {
            $arguments = $fields['arguments'];
            if (count($fields) !== 2 || !is_array($arguments) || array_keys($arguments) !== ['target']
                || $this->hasMultipleEntries('arguments')
                || !is_string($arguments['target']) || trim($arguments['target']) === '') {
                throw new ResponseParseException('Attack requires exactly one target.');
            }
            $fields = ['action' => 'attack', 'target' => $arguments['target']];
        }
        $declared = array_intersect_key($fields, $this->getFieldDefinitions());
        if (in_array($fields['action'], $this->noExtraFieldsActions, true) && count($fields) !== count($declared)) {
            throw new ResponseParseException('The selected action has an undeclared field.');
        }

        return $declared;
    }

    /**
     * Returns the four fields, after "request" when it is asked for. Only "action" must be in the reply: a model without schema support often
     * leaves out the arguments it does not use, and ActionResolver::fieldsFor() checks each action's own.
     *
     * @return array<string, FieldDefinition>
     */
    public function getFieldDefinitions(): array
    {
        $request = $this->withRequest
            ? ['request' => FieldDefinition::optionalString('The exact words of the line that ask for or say the action, copied from the data, or an empty string.')]
            : [];

        return $request + [
            'action' => FieldDefinition::requiredString(
                'The one action that carries out the intent, or "none".',
                false,
                [...array_values(array_unique($this->actionNames)), self::NONE]
            ),
            'target' => FieldDefinition::optionalString('Who or where the action is aimed at, exactly as listed, or an empty string.'),
            'item' => FieldDefinition::optionalString('The item the action uses, written as that action asks: an offered base FormID when it lists them, otherwise the exact item name. An empty string when the action uses no item.'),
            'amount' => new FieldDefinition('integer', false, 'A quantity or price the action uses, or 0.'),
        ];
    }

    /**
     * Returns the schema name sent to providers.
     */
    public function getSchemaName(): string
    {
        return 'action_resolution';
    }

    /**
     * Returns the provider schema in strict mode, which asks for every field; the parser itself needs only "action".
     *
     * @return array<string, mixed>
     */
    public function getJsonSchema(): array
    {
        $schema = parent::getJsonSchema();
        $schema['strict'] = true;
        $schema['schema']['required'] = array_keys($schema['schema']['properties']);

        return $schema;
    }
}

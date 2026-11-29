<?php

declare(strict_types=1);

namespace Pandora\Exceptions;

/**
 * A change to an agent was refused. Refused, never silently dropped: a field
 * owned by a definition class can only change there, and accepting the edit
 * only for the next deploy to revert it would leave nothing in the logs.
 */
final class AgentChangeRefused extends PandoraException
{
    /**
     * @param list<string> $keys
     */
    private function __construct(string $message, public readonly array $keys = [])
    {
        parent::__construct($message);
    }

    /**
     * @param list<string> $keys
     */
    public static function managedByDefinition(array $keys, string $definitionClass): self
    {
        return new self(
            sprintf('[%s] defined by %s and can only be changed there. Nothing was saved.', implode(', ', $keys), $definitionClass),
            $keys,
        );
    }

    public static function definitionInstalled(string $definitionClass): self
    {
        return new self("This agent is defined by {$definitionClass}. Remove the class from the host application to delete it.");
    }

    public static function unusableName(): self
    {
        return new self('That name does not produce a usable slug. Use one with letters or digits in it.');
    }

    /**
     * @param list<string> $keys
     */
    public static function notEditable(array $keys): self
    {
        return new self(sprintf('[%s] cannot be set through the agent manager.', implode(', ', $keys)), $keys);
    }

    public function userMessage(): string
    {
        return $this->getMessage();
    }
}

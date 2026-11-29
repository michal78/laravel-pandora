<?php

declare(strict_types=1);

namespace Pandora\Exceptions;

final class SkillChangeRefused extends PandoraException
{
    public static function unusableName(): self
    {
        return new self('That name does not produce a usable slug. Use one with letters or digits in it.');
    }

    public static function invalidLocale(string $locale): self
    {
        return new self("[{$locale}] is not a valid locale tag.");
    }

    public static function notDefault(): self
    {
        return new self('Variants are created from the default (locale-less) skill.');
    }

    /**
     * @param list<string> $keys
     */
    public static function notEditable(array $keys): self
    {
        return new self(sprintf('[%s] cannot be set through the skill manager.', implode(', ', $keys)));
    }

    public function userMessage(): string
    {
        return $this->getMessage();
    }
}

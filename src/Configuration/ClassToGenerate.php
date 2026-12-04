<?php

declare(strict_types=1);

namespace Liip\Serializer\Configuration;

final readonly class ClassToGenerate
{
    /**
     * @param class-string                $className
     * @param list<string>|null           $versions
     * @param list<GroupCombination>|null $groupCombinations
     */
    public function __construct(
        private string $className,
        private ?array $versions = null,
        private ?array $groupCombinations = null,
    ) {
    }

    /**
     * @return class-string
     */
    public function getClassName(): string
    {
        return $this->className;
    }

    /**
     * @return list<GroupCombination>|null
     */
    public function getGroupCombinations(): ?array
    {
        return $this->groupCombinations;
    }

    /**
     * @return list<string>|null
     */
    public function getVersions(): ?array
    {
        return $this->versions;
    }
}

<?php

declare(strict_types=1);

namespace Tests\Liip\Serializer\Unit\Configuration;

use Liip\Serializer\Configuration\ClassDiscovery;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Liip\Serializer\Fixtures\Discovery\Concrete;
use Tests\Liip\Serializer\Fixtures\Discovery\Internal\Hidden;
use Tests\Liip\Serializer\Fixtures\Discovery\PrivateConstructor;
use Tests\Liip\Serializer\Fixtures\Discovery\Sub\Nested;

class ClassDiscoveryTest extends TestCase
{
    private const string NAMESPACE = 'Tests\Liip\Serializer\Fixtures\Discovery';

    private const string DIRECTORY = __DIR__.'/../../Fixtures/Discovery';

    /**
     * @param list<class-string> $expected
     */
    #[DataProvider('provideFindClassesCases')]
    public function testFindClasses(string $resource, array $expected): void
    {
        self::assertSame($expected, new ClassDiscovery()->findClasses($resource, self::NAMESPACE));
    }

    /**
     * @return iterable<string, array{string, list<class-string>}>
     */
    public static function provideFindClassesCases(): iterable
    {
        yield 'directory' => [self::DIRECTORY, [Concrete::class, Hidden::class, PrivateConstructor::class, Nested::class]];
        yield 'directory with trailing slash' => [self::DIRECTORY.'/', [Concrete::class, Hidden::class, PrivateConstructor::class, Nested::class]];
        yield 'glob includes matched directories recursively' => [self::DIRECTORY.'/*', [Concrete::class, Hidden::class, PrivateConstructor::class, Nested::class]];
        yield 'glob for files only' => [self::DIRECTORY.'/*.php', [Concrete::class, PrivateConstructor::class]];
        yield 'brace glob' => [self::DIRECTORY.'/{Sub,Internal}', [Hidden::class, Nested::class]];
        yield 'double star glob' => [self::DIRECTORY.'/**/Nested.php', [Nested::class]];
        yield 'single file' => [self::DIRECTORY.'/Concrete.php', [Concrete::class]];
        yield 'glob without match' => [self::DIRECTORY.'/Missing*', []];
    }

    public function testNamespaceIsNormalized(): void
    {
        $classes = new ClassDiscovery()->findClasses(self::DIRECTORY.'/Sub', '\\'.self::NAMESPACE.'\Sub\\');

        self::assertSame([Nested::class], $classes);
    }

    /**
     * @param list<string>       $exclude
     * @param list<class-string> $expected
     */
    #[DataProvider('provideFindClassesWithExcludeCases')]
    public function testFindClassesWithExclude(array $exclude, array $expected): void
    {
        self::assertSame($expected, new ClassDiscovery()->findClasses(self::DIRECTORY.'/*', self::NAMESPACE, $exclude));
    }

    /**
     * @return iterable<string, array{list<string>, list<class-string>}>
     */
    public static function provideFindClassesWithExcludeCases(): iterable
    {
        yield 'directory' => [[self::DIRECTORY.'/Internal'], [Concrete::class, PrivateConstructor::class, Nested::class]];
        yield 'file' => [[self::DIRECTORY.'/Concrete.php'], [Hidden::class, PrivateConstructor::class, Nested::class]];
        yield 'glob' => [[self::DIRECTORY.'/{Sub,Internal}'], [Concrete::class, PrivateConstructor::class]];
        yield 'several patterns' => [[self::DIRECTORY.'/Sub', self::DIRECTORY.'/Private*.php'], [Concrete::class, Hidden::class]];
        yield 'pattern without match' => [[self::DIRECTORY.'/Missing', self::DIRECTORY.'/Missing*'], [Concrete::class, Hidden::class, PrivateConstructor::class, Nested::class]];
    }

    /**
     * @param list<string> $exclude
     */
    #[DataProvider('provideFindClassesRejectsInvalidArgumentsCases')]
    public function testFindClassesRejectsInvalidArguments(string $resource, array $exclude): void
    {
        $this->expectException(\InvalidArgumentException::class);

        new ClassDiscovery()->findClasses($resource, self::NAMESPACE, $exclude);
    }

    /**
     * @return iterable<string, array{string, list<string>}>
     */
    public static function provideFindClassesRejectsInvalidArgumentsCases(): iterable
    {
        yield 'relative resource' => ['tests/Fixtures/Discovery', []];
        yield 'relative exclude' => [self::DIRECTORY, ['Internal']];
        yield 'missing resource' => [self::DIRECTORY.'/Missing', []];
        yield 'missing resource prefix' => [self::DIRECTORY.'/Missing/*', []];
        yield 'exclude outside of resource' => [self::DIRECTORY.'/Sub', [self::DIRECTORY.'/Internal']];
        yield 'exclude with similar prefix' => [self::DIRECTORY.'/Sub', [self::DIRECTORY.'/SubOther']];
        yield 'file without expected class' => [__DIR__.'/../../Fixtures/DiscoveryMismatch', []];
    }
}

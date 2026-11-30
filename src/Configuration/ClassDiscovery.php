<?php

declare(strict_types=1);

namespace Liip\Serializer\Configuration;

use Symfony\Component\Config\Resource\GlobResource;
use Symfony\Component\Filesystem\Filesystem;

/**
 * @internal
 */
final class ClassDiscovery
{
    private const string CLASS_NAME_PATTERN = '/^[a-zA-Z_\x7f-\xff][a-zA-Z0-9_\x7f-\xff]*+(?:\\\[a-zA-Z_\x7f-\xff][a-zA-Z0-9_\x7f-\xff]*+)*+$/';

    /**
     * @param list<string> $excludePatterns
     *
     * @return list<class-string>
     */
    public function findClasses(string $resource, string $namespace, array $excludePatterns = []): array
    {
        if (!class_exists(GlobResource::class)) {
            throw new \LogicException('You\'ll need to install the `symfony/config` package to discover classes from a resource.');
        }

        [$prefix, $pattern] = $this->splitPattern($resource);
        if (!file_exists($prefix)) {
            throw new \InvalidArgumentException(\sprintf('The resource "%s" does not exist.', $resource));
        }
        $prefix = $this->normalizePath((string) realpath($prefix));

        $excludePaths = $this->findExcludePaths($excludePatterns, $prefix, $resource);
        $namespacePrefix = '' === trim($namespace, '\\') ? '' : trim($namespace, '\\').'\\';
        $classPrefixLength = \strlen(is_file($prefix) ? \dirname($prefix) : $prefix) + 1;

        $classes = [];
        $globResource = new GlobResource($prefix, $pattern, true, false, $excludePaths);
        foreach ($globResource as $path => $_) {
            $path = $this->normalizePath($path);
            if (!str_ends_with($path, '.php')) {
                continue;
            }

            $class = $namespacePrefix.str_replace('/', '\\', substr($path, $classPrefixLength, -4));
            if (!preg_match(self::CLASS_NAME_PATTERN, $class)) {
                continue;
            }

            if (!class_exists($class) && !interface_exists($class) && !trait_exists($class)) {
                throw new \InvalidArgumentException(\sprintf('Expected to find class "%s" in file "%s" while discovering classes from resource "%s", but it was not found. Check the namespace for the resource.', $class, $path, $resource));
            }

            $reflection = new \ReflectionClass($class);
            if ($reflection->isInterface() || $reflection->isTrait() || $reflection->isEnum() || $reflection->isAbstract()) {
                continue;
            }

            $classes[] = $reflection->getName();
        }

        sort($classes);

        return $classes;
    }

    /**
     * @param list<string> $excludePatterns
     *
     * @return array<string, true>
     */
    private function findExcludePaths(array $excludePatterns, string $prefix, string $resource): array
    {
        $excludePaths = [];
        foreach ($excludePatterns as $excludePattern) {
            [$excludePrefix, $pattern] = $this->splitPattern($excludePattern);
            if (!file_exists($excludePrefix)) {
                continue;
            }

            $excludePrefix = $this->normalizePath((string) realpath($excludePrefix));
            if ($excludePrefix !== $prefix && !str_starts_with($excludePrefix, $prefix.'/')) {
                throw new \InvalidArgumentException(\sprintf('The exclude pattern "%s" must be a subset of the resource "%s".', $excludePattern, $resource));
            }

            $globResource = new GlobResource($excludePrefix, $pattern, true, true);
            foreach ($globResource as $path => $_) {
                $excludePaths[rtrim($this->normalizePath($path), '/')] = true;
            }
        }

        return $excludePaths;
    }

    /**
     * @return array{string, string}
     */
    private function splitPattern(string $pattern): array
    {
        $pattern = $this->normalizePath($pattern);
        $filesystem = new Filesystem();
        if (!$filesystem->isAbsolutePath($pattern)) {
            throw new \InvalidArgumentException(\sprintf('The path "%s" must be absolute.', $pattern));
        }

        $globStart = strcspn($pattern, '*?{[');
        if (\strlen($pattern) === $globStart) {
            return [$pattern, ''];
        }

        $prefix = \dirname(substr($pattern, 0, $globStart + 1));

        return [$prefix, substr($pattern, \strlen($prefix))];
    }

    private function normalizePath(string $path): string
    {
        return str_replace('\\', '/', $path);
    }
}

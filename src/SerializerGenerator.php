<?php

declare(strict_types=1);

namespace Liip\Serializer;

use Liip\MetadataParser\Builder;
use Liip\MetadataParser\Metadata\AbstractPropertyType;
use Liip\MetadataParser\Metadata\ClassDiscriminatorMetadata;
use Liip\MetadataParser\Metadata\ClassMetadata;
use Liip\MetadataParser\Metadata\PropertyMetadata;
use Liip\MetadataParser\Metadata\PropertyType;
use Liip\MetadataParser\Metadata\PropertyTypeClass;
use Liip\MetadataParser\Metadata\PropertyTypeDateTime;
use Liip\MetadataParser\Metadata\PropertyTypeEnum;
use Liip\MetadataParser\Metadata\PropertyTypeIterable;
use Liip\MetadataParser\Metadata\PropertyTypePrimitive;
use Liip\MetadataParser\Metadata\PropertyTypeUnion;
use Liip\MetadataParser\Metadata\PropertyTypeUnknown;
use Liip\MetadataParser\Reducer\GroupReducer;
use Liip\MetadataParser\Reducer\PreferredReducer;
use Liip\MetadataParser\Reducer\TakeBestReducer;
use Liip\MetadataParser\Reducer\VersionReducer;
use Liip\Serializer\Configuration\GeneratorConfiguration;
use Liip\Serializer\Configuration\GroupCombination;
use Liip\Serializer\Path\ModelPath;
use Liip\Serializer\Template\Serialization;
use Symfony\Component\Filesystem\Filesystem;

final readonly class SerializerGenerator
{
    private const string FILENAME_PREFIX = 'serialize';

    private Filesystem $filesystem;

    private ExclusionResolver $exclusionResolver;

    public function __construct(
        private Serialization $templating,
        private GeneratorConfiguration $configuration,
        private string $cacheDirectory,
    ) {
        $this->filesystem = new Filesystem();
        $this->exclusionResolver = new ExclusionResolver($configuration->shouldEvaluateExpressions());
    }

    /**
     * @param list<string> $serializerGroups
     */
    public static function buildSerializerFunctionName(string $className, ?string $apiVersion, array $serializerGroups): string
    {
        $functionName = self::FILENAME_PREFIX.'_'.$className;
        if (\count($serializerGroups)) {
            $functionName .= '_'.implode('_', $serializerGroups);
        }
        if (null !== $apiVersion) {
            $functionName .= '_'.$apiVersion;
        }

        return preg_replace('/[^a-zA-Z0-9_]/', '_', $functionName);
    }

    public function generate(Builder $metadataBuilder): void
    {
        $this->filesystem->mkdir($this->cacheDirectory);

        foreach ($this->configuration->getSerializerClasses() as $classToGenerate) {
            $groupCombinations = $classToGenerate->getGroupCombinations() ?? [new GroupCombination([])];

            foreach ($groupCombinations as $groupCombination) {
                $className = $classToGenerate->getClassName();
                $versions = $groupCombination->getVersions() ?? $classToGenerate->getVersions() ?? [''];

                foreach ($versions as $version) {
                    $groups = $groupCombination->getGroups();
                    if ('' === $version) {
                        if ([] === $groups) {
                            $metadata = $metadataBuilder->build($className, [
                                new PreferredReducer(),
                                new TakeBestReducer(),
                            ]);
                            $this->writeFile($className, null, [], $metadata);
                        } else {
                            $metadata = $metadataBuilder->build($className, [
                                new GroupReducer($groups),
                                new PreferredReducer(),
                                new TakeBestReducer(),
                            ]);
                            $this->writeFile($className, null, $groups, $metadata);
                        }
                    } else {
                        $metadata = $metadataBuilder->build($className, [
                            new VersionReducer($version),
                            new GroupReducer($groups),
                            new TakeBestReducer(),
                        ]);
                        $this->writeFile($className, $version, $groups, $metadata);
                    }
                }
            }
        }
    }

    /**
     * @param list<string> $serializerGroups
     */
    private function writeFile(
        string $className,
        ?string $apiVersion,
        array $serializerGroups,
        ClassMetadata $classMetadata,
    ): void {
        $functionName = self::buildSerializerFunctionName($className, $apiVersion, $serializerGroups);

        $arrayPath = Serialization::varJsonPath();
        $modelPath = Serialization::varModel();
        $code = $this->generateCodeForClass($classMetadata, $arrayPath, $modelPath);
        $code = $this->templating->renderFunction($functionName, $className, $code, $this->exclusionResolver->isEnabled());

        $this->filesystem->dumpFile(\sprintf('%s/%s.php', $this->cacheDirectory, $functionName), $code);
    }

    /**
     * @param array<string, positive-int> $stack
     */
    private function generateCodeForClass(
        ClassMetadata $classMetadata,
        ModelPath $target,
        ModelPath $modelPath,
        array $stack = [],
        int $depth = 0,
    ): string {
        $className = $classMetadata->getClassName();
        $handler = $this->configuration->findSerializerHandlerForClass($className);
        if (null !== $handler) {
            $code = $this->templating->renderAssign($target, $handler->generateSerializeExpression($className, "{$modelPath}"));

            return $this->generateCodeWithSerializeMethodCalls($classMetadata, $modelPath, $code);
        }

        $discriminatorMetadata = $classMetadata->getDiscriminatorMetadata();
        $properties = $classMetadata->getProperties();
        if ($discriminatorMetadata instanceof ClassDiscriminatorMetadata && $discriminatorMetadata->baseClass == $className) {
            return $this->generateCodeForDiscriminatorClass($classMetadata, $target, $modelPath, $stack, $depth);
        }

        $stack[$className] = ($stack[$className] ?? 0) + 1;

        $isRootLevel = 0 === $depth;
        $nestedTarget = $isRootLevel ? $target : new ModelPath('object'.$depth);

        $code = '';
        $initialValues = [];
        if ($discriminatorMetadata) {
            $initialValues[$discriminatorMetadata->propertyName] = [
                'key' => var_export($discriminatorMetadata->propertyName, true),
                'value' => var_export($discriminatorMetadata->value, true),
            ];
        }
        if ($this->configuration->shouldSerializeNull()) {
            foreach ($properties as $key => $property) {
                if ($this->mightOmitKey($property, $stack)) {
                    continue;
                }

                $type = $property->getType();
                $modelPropertyPath = $property->getAccessor()->hasGetterMethod()
                    ? $modelPath->withPath($property->getAccessor()->getGetterMethod().'()')
                    : $modelPath->withPath($property->getName());
                $expression = $this->generateCodeForFieldTypeValue($type, $modelPropertyPath);
                if (null === $expression || $this->fieldTypeRequiresExplicitNullSet($type)) {
                    continue;
                }

                $serializedName = $property->getSerializedName();
                $initialValues[$serializedName] = [
                    'key' => var_export($serializedName, true),
                    'value' => $expression,
                ];
                unset($properties[$key]);
            }
        }
        foreach ($properties as $propertyMetadata) {
            $code .= $this->generateCodeForField($propertyMetadata, $nestedTarget, $modelPath, $stack, $depth);
        }

        $classCode = $this->templating->renderClass($nestedTarget, $code, initialValues: $initialValues, withEmptyObject: $this->mightBeEmpty($classMetadata, $stack));
        $built = $this->generateCodeWithSerializeMethodCalls($classMetadata, $modelPath, $classCode);
        if (!$isRootLevel) {
            $built .= $this->templating->renderAssign($target, "{$nestedTarget}");
        }

        return $this->generateCodeForClassExclusion($classMetadata, $target, $modelPath, $built, $isRootLevel);
    }

    private function generateCodeWithSerializeMethodCalls(ClassMetadata $classMetadata, ModelPath $modelPath, string $code): string
    {
        $preCode = $this->generateCodeForMethodCalls($modelPath, $classMetadata->getPreSerializeMethods());
        $postCode = $this->generateCodeForMethodCalls($modelPath, $classMetadata->getPostSerializeMethods());

        return $preCode.$code.$postCode;
    }

    /**
     * @param string[] $methods
     */
    private function generateCodeForMethodCalls(ModelPath $modelPath, array $methods): string
    {
        $code = '';
        foreach ($methods as $method) {
            $code .= $this->templating->renderMethodCall($modelPath, $method);
        }

        return $code;
    }

    /**
     * @param array<string, positive-int> $stack
     */
    private function mightBeEmpty(ClassMetadata $classMetadata, array $stack): bool
    {
        if (!$this->configuration->shouldSerializeNull()) {
            return true;
        }

        return array_all($classMetadata->getProperties(), fn (PropertyMetadata $property): bool => $this->mightOmitKey($property, $stack));
    }

    /**
     * @param array<string, positive-int> $stack
     */
    private function mightOmitKey(PropertyMetadata $property, array $stack): bool
    {
        return $property->isInline()
            || $property->isSkipWhenEmpty()
            || null !== $this->exclusionResolver->excludeIf($property)
            || Recursion::hasMaxDepthReached($property, $stack);
    }

    private function generateCodeForClassExclusion(
        ClassMetadata $classMetadata,
        ModelPath $target,
        ModelPath $modelPath,
        string $code,
        bool $isRootLevel,
    ): string {
        $excludeIf = $this->exclusionResolver->excludeIf($classMetadata);
        if (null === $excludeIf) {
            return $code;
        }

        $excludedCode = match (true) {
            $isRootLevel => $this->templating->renderAssign($target, '$emptyObjectAndHashmap'),
            $this->configuration->shouldSerializeNull() => $this->templating->renderAssign($target, 'null'),
            default => null,
        };

        return $this->templating->renderExcludeIfConditional($excludeIf, $modelPath, $code, $excludedCode);
    }

    /**
     * @param array<string, positive-int> $stack
     */
    private function generateCodeForDiscriminatorClass(
        ClassMetadata $classMetadata,
        ModelPath $target,
        ModelPath $modelPath,
        array $stack = [],
        int $depth = 0,
    ): string {
        $code = '';
        $discriminatorMetadata = $classMetadata->getDiscriminatorMetadata();
        foreach ($discriminatorMetadata->classMap as $class) {
            $innerCode = $this->generateCodeForClass($discriminatorMetadata->getMetadataForClass($class), $target, $modelPath, $stack, $depth);
            $code .= $this->templating->renderInstanceOfConditional($modelPath, $class, $innerCode);
        }

        return $code;
    }

    /**
     * @param array<string, positive-int> $stack
     */
    private function generateCodeForField(
        PropertyMetadata $propertyMetadata,
        ModelPath $target,
        ModelPath $modelPath,
        array $stack,
        int $depth = 0,
    ): string {
        if (Recursion::hasMaxDepthReached($propertyMetadata, $stack)) {
            return '';
        }

        if ($propertyMetadata->isInline()) {
            $inlineVariable = ModelPath::tempVariable([(string) $modelPath, 'inline', $propertyMetadata->getName()]);
            $code = $this->generateCodeForFieldValue($propertyMetadata, $inlineVariable, $modelPath, $stack, $depth);
            $code = $this->templating->renderInline($target, $inlineVariable, $code);
        } else {
            $fieldTarget = $target->withArrayLiteral($propertyMetadata->getSerializedName());
            $code = $this->generateCodeForFieldValue($propertyMetadata, $fieldTarget, $modelPath, $stack, $depth);
        }

        $excludeIf = $this->exclusionResolver->excludeIf($propertyMetadata);
        if (null === $excludeIf) {
            return $code;
        }

        return $this->templating->renderExcludeIfConditional($excludeIf, $modelPath, $code);
    }

    /**
     * @param array<string, positive-int> $stack
     */
    private function generateCodeForFieldValue(
        PropertyMetadata $propertyMetadata,
        ModelPath $fieldTarget,
        ModelPath $modelPath,
        array $stack,
        int $depth,
    ): string {
        $modelProperty = $modelPath->withPath($propertyMetadata->getName());
        $type = $propertyMetadata->getType();
        $requiresExplicitNullSet = $this->fieldTypeRequiresExplicitNullSet($type);
        $shouldSerializeNull = $this->configuration->shouldSerializeNull();
        $setNull = $shouldSerializeNull ? $this->templating->renderAssign($fieldTarget, 'null') : null;
        // The conditionals are null checks, so expressions under one can assume non-null types
        $nonNullType = ($type instanceof AbstractPropertyType) ? $type->asNullable(false) : $type;

        if ($propertyMetadata->isSkipWhenEmpty()) {
            return $this->generateCodeForSkipWhenEmptyField($propertyMetadata, $fieldTarget, $modelPath, $stack, $depth);
        }

        if ($propertyMetadata->getAccessor()->hasGetterMethod()) {
            $tempVariable = ModelPath::tempVariable([(string) $modelPath, ucfirst($propertyMetadata->getName())]);
            $value = $modelPath->withPath($propertyMetadata->getAccessor()->getGetterMethod().'()');

            if ($shouldSerializeNull && !$requiresExplicitNullSet) {
                return $this->generateCodeForFieldType($type, $fieldTarget, $value, $stack)."\n";
            }

            return $this->templating->renderConditional(
                $this->templating->renderTempVariable($tempVariable, "{$value}"),
                $this->generateCodeForFieldType($nonNullType, $fieldTarget, $tempVariable, $stack, $depth + 1),
                $setNull
            );
        }

        if (!$propertyMetadata->isPublic()) {
            throw new \Exception(\sprintf('Property %s is not public and no getter has been defined. Stack %s', $modelProperty, var_export($stack, true)));
        }

        if ($shouldSerializeNull && !$requiresExplicitNullSet) {
            return $this->generateCodeForFieldType($type, $fieldTarget, $modelProperty, $stack, $depth + 1)."\n";
        }

        // thanks to the `if ($shouldSerializeNull && !$requiresExplicitNullSet)`, we know we need an if-else to contain the 2 cases (null and non-null).
        $serializeField = $this->generateCodeForFieldType($nonNullType, $fieldTarget, $modelProperty, $stack, $depth + 1);

        return $this->templating->renderConditional((string) $modelProperty, $serializeField, $shouldSerializeNull ? $setNull : null);
    }

    /**
     * @param array<string, positive-int> $stack
     */
    private function generateCodeForSkipWhenEmptyField(
        PropertyMetadata $propertyMetadata,
        ModelPath $fieldTarget,
        ModelPath $modelPath,
        array $stack,
        int $depth,
    ): string {
        $type = $propertyMetadata->getType();
        $nonNullType = ($type instanceof AbstractPropertyType) ? $type->asNullable(false) : $type;

        if ($propertyMetadata->getAccessor()->hasGetterMethod()) {
            $tempVariable = ModelPath::tempVariable([(string) $modelPath, ucfirst($propertyMetadata->getName())]);
            $value = $modelPath->withPath($propertyMetadata->getAccessor()->getGetterMethod().'()');

            return $this->templating->renderNonEmptyConditional(
                $tempVariable,
                $this->generateCodeForFieldType($nonNullType, $fieldTarget, $tempVariable, $stack, $depth + 1),
                $this->templating->renderTempVariable($tempVariable, "{$value}")
            );
        }

        $modelProperty = $modelPath->withPath($propertyMetadata->getName());
        if (!$propertyMetadata->isPublic()) {
            throw new \Exception(\sprintf('Property %s is not public and no getter has been defined. Stack %s', $modelProperty, var_export($stack, true)));
        }

        return $this->templating->renderNonEmptyConditional(
            $modelProperty,
            $this->generateCodeForFieldType($nonNullType, $fieldTarget, $modelProperty, $stack, $depth + 1)
        );
    }

    /**
     * Whether a PropertyType requires the target to be set to null in a separate statement (returns true), or its expression already allows the null case (returns false)
     *
     * @param PropertyType<*> $type
     *
     * @return bool True if the type needs a separate statement for the null case
     */
    private function fieldTypeRequiresExplicitNullSet(PropertyType $type): bool
    {
        if (!$type->isNullable()) {
            return false;
        }

        switch ($type) {
            case $type instanceof PropertyTypePrimitive:
            case $type instanceof PropertyTypeUnknown:
            case $type instanceof PropertyTypeDateTime: // can use the null-check operator
            case $type instanceof PropertyTypeEnum: // can use the null-check operator
                return false;

            case $type instanceof PropertyTypeClass:
            case $type instanceof PropertyTypeIterable:
                return true;

            case $type instanceof PropertyTypeUnion:
        }

        return true;
    }

    /**
     * @param PropertyType<*> $type
     */
    private function generateCodeForFieldTypeValue(PropertyType $type, ModelPath $modelPropertyPath): ?string
    {
        switch ($type) {
            case $type instanceof PropertyTypeDateTime:
                $dateFormat = $type->getFormat() ?: \DateTimeInterface::ISO8601;

                return $this->templating->renderDateTime((string) $modelPropertyPath, $dateFormat, $type->isNullable());

            case $type instanceof PropertyTypePrimitive:
            case $type instanceof PropertyTypeUnknown:
                // for arrays of scalars, copy the field even when it's an empty array
                return (string) $modelPropertyPath;

            case $type instanceof PropertyTypeEnum:
                $valueAccess = $type->shouldSerializeAsValue() ? 'value' : 'name';

                return (string) $modelPropertyPath->withPath($valueAccess, $type->isNullable());

            case $type instanceof PropertyTypeIterable:
                $leafType = $type->getLeafType();
                if (($leafType instanceof PropertyTypePrimitive) || ($this->configuration->shouldAllowGenericArrays() && ($leafType instanceof PropertyTypeUnknown))) {
                    return (string) $modelPropertyPath;
                }

                return null;
        }

        return null;
    }

    /**
     * @param PropertyType<*>             $type
     * @param array<string, positive-int> $stack
     */
    private function generateCodeForFieldType(
        PropertyType $type,
        ModelPath $target,
        ModelPath $modelPropertyPath,
        array $stack,
        int $depth = 0,
    ): string {
        switch ($type) {
            case $type instanceof PropertyTypeDateTime:
            case $type instanceof PropertyTypePrimitive:
            case $type instanceof PropertyTypeUnknown:
            case $type instanceof PropertyTypeEnum:
                // for arrays of scalars, copy the field even when it's an empty array
                return $this->templating->renderAssign($target, $this->generateCodeForFieldTypeValue($type, $modelPropertyPath));

            case $type instanceof PropertyTypeClass:
                return $this->generateCodeForClass($type->getClassMetadata(), $target, $modelPropertyPath, $stack, $depth);

            case $type instanceof PropertyTypeIterable:
                return $this->generateCodeForArray($type, $target, $modelPropertyPath, $stack, $depth);

            case $type instanceof PropertyTypeUnion:
                return $this->generateCodeForUnion($type, $target, $modelPropertyPath, $stack, $depth);

            default:
                throw new \Exception('Unexpected type '.$type::class.' at '.$modelPropertyPath);
        }
    }

    /**
     * @param PropertyTypeIterable<*>     $type
     * @param array<string, positive-int> $stack
     */
    private function generateCodeForArray(
        PropertyTypeIterable $type,
        ModelPath $target,
        ModelPath $modelPath,
        array $stack,
        int $depth = 0,
    ): string {
        $index = new ModelPath('index'.$depth);
        $arrayVar = new ModelPath('array'.$depth);
        $value = new ModelPath('value'.$depth);

        $subType = $type->getSubType();
        $listTarget = $arrayVar;
        $itemTarget = $listTarget->withArray("{$index}");

        if ($subType instanceof PropertyTypeUnknown && $this->configuration->shouldAllowGenericArrays()) {
            return $this->templating->renderArrayAssign($target, "{$modelPath}");
        }

        if ($subType instanceof PropertyTypePrimitive) {
            return $this->renderLastArray($type, "{$target}", "{$modelPath}");
        }

        switch ($subType) {
            case $subType instanceof PropertyTypeIterable:
                $innerCode = $this->generateCodeForArray($subType, $itemTarget, $value, $stack, $depth + 1);
                break;

            case $subType instanceof PropertyTypeEnum:
                $innerCode = $this->generateCodeForFieldType($subType, $itemTarget, $value, $stack, $depth + 1);
                break;

            case $subType instanceof PropertyTypeClass:
                $innerCode = $this->generateCodeForClass($subType->getClassMetadata(), $itemTarget, $value, $stack, $depth + 1);
                break;

            default:
                throw new \Exception('Unexpected array subtype '.$subType::class);
        }

        if ('' === $innerCode) {
            if ($type->isHashmap()) {
                return $this->templating->renderLoopHashmapEmpty($target);
            }

            return $this->templating->renderLoopArrayEmpty($target);
        }

        $loop = $this->templating->renderLoopArray($listTarget, $modelPath, $index, $value, $innerCode);

        // Excluded items leave gaps in the keys, and a list with gaps is encoded as a JSON object.
        if (!$type->isHashmap() && !$this->configuration->shouldSerializeNull() && $this->exclusionResolver->typeMayBeExcluded($subType)) {
            return $loop.$this->templating->renderAssign($target, "\\array_values({$listTarget})");
        }

        return $loop.$this->renderLastArray($type, "{$target}", "{$listTarget}");
    }

    /**
     * @param PropertyTypeIterable<*> $type
     */
    private function renderLastArray(PropertyTypeIterable $type, string $target, string $listTarget): string
    {
        if ($type->isHashmap()) {
            return $this->templating->renderHashmap($target, $listTarget);
        }

        return $this->templating->renderArrayAssign($target, $listTarget);
    }

    /**
     * @param array<string, positive-int> $stack
     */
    private function generateCodeForUnion(
        PropertyTypeUnion $subType,
        ModelPath $target,
        ModelPath $modelPath,
        array $stack,
        int $depth = 0,
    ): string {
        $code = '';

        $types = $subType->getTypes();
        $typesWithoutPrimitives = array_filter($types, static function (PropertyType $subType): bool {
            return !($subType instanceof PropertyTypePrimitive || $subType instanceof PropertyTypeUnknown);
        });

        $hasPrimitives = \count($types) !== \count($typesWithoutPrimitives);
        if ($hasPrimitives) {
            $innerCode = $this->templating->renderAssign("{$target}", "{$modelPath}");
            $code .= $this->templating->renderPrimitiveConditional($modelPath, $innerCode);
        }

        foreach ($typesWithoutPrimitives as $subType) {
            switch ($subType::class) {
                case PropertyTypeClass::class:
                    $innerCode = $this->generateCodeForFieldType($subType, $target, $modelPath, $stack, $depth);
                    $code .= $this->templating->renderInstanceOfConditional($modelPath, $subType->getClassName(), $innerCode);
                    break;
                case PropertyTypeIterable::class:
                    $innerCode = $this->generateCodeForArray($subType, $target, $modelPath, $stack, $depth);
                    $code .= $this->templating->renderArrayConditional($modelPath, $innerCode);
                    break;
            }
        }

        return $code;
    }

    public static function isPrimitive(mixed $data): bool
    {
        if (\is_array($data)) {
            return false;
        }

        return null === $data || \is_scalar($data);
    }

    /**
     * @param PropertyTypeIterable<*> $type
     *
     * @phpstan-ignore method.unused
     */
    private static function isArrayForPrimitive(PropertyTypeIterable $type): bool
    {
        do {
            $type = $type->getSubType();
            if ($type instanceof PropertyTypePrimitive) {
                return true;
            }
        } while ($type instanceof PropertyTypeIterable);

        return false;
    }
}

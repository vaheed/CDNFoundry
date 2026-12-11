<?php

namespace App\Support;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Routing\Route;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Password;
use PhpParser\Node;
use PhpParser\Node\Expr;
use PhpParser\Node\Stmt;
use PhpParser\NodeFinder;
use PhpParser\NodeTraverser;
use PhpParser\NodeVisitor\NameResolver;
use PhpParser\ParserFactory;
use ReflectionClass;
use ReflectionMethod;

/**
 * Reads a route's controller source to describe its operation in the OpenAPI contract: the fields its validation
 * accepts and the fields its API resource returns. Only literal rules and keys are read; anything computed at run
 * time is left out rather than guessed, so the contract never claims more than the code shows.
 */
final class OpenApiDescriber
{
    private const ALLOWED_FUNCTIONS = ['implode', 'array_keys', 'array_values', 'count', 'array_merge', 'strtoupper', 'strtolower', 'array_map'];

    /** @var array<string, array<Node>> parsed files, by path */
    private array $files = [];

    private NodeFinder $finder;

    public function __construct()
    {
        $this->finder = new NodeFinder;
    }

    /**
     * The validation rules a route's action applies to its input, by field name, as lists of rule strings.
     *
     * @return array<string, list<string>>
     */
    public function rules(Route $route): array
    {
        $method = $this->actionMethod($route);
        if ($method === null) {
            return [];
        }
        $rules = [];
        foreach ($method['reflection']->getParameters() as $parameter) {
            $type = $parameter->getType();
            if ($type instanceof \ReflectionNamedType && ! $type->isBuiltin() && is_subclass_of($type->getName(), FormRequest::class)) {
                $rules += $this->rulesOfMethod($type->getName(), 'rules');
            }
        }

        return $rules + $this->rulesIn($method['node'], $method['class'], 1);
    }

    /**
     * The fields of the API resource a route's action returns, with the schema each value shows, and whether the
     * response holds a list of them.
     *
     * @return array{properties: array<string, array<string, mixed>>, list: bool}|null
     */
    public function responseFields(Route $route): ?array
    {
        $method = $this->actionMethod($route);
        if ($method === null) {
            return null;
        }
        foreach ($this->finder->find($method['node'], fn (Node $node): bool => $node instanceof Expr\StaticCall || $node instanceof Expr\New_) as $call) {
            if (! $call instanceof Expr\StaticCall && ! $call instanceof Expr\New_) {
                continue;
            }
            $class = $call->class instanceof Node\Name ? $call->class->toString() : null;
            if ($class === null || ! is_subclass_of($class, JsonResource::class)) {
                continue;
            }
            $list = $call instanceof Expr\StaticCall && $call->name instanceof Node\Identifier && $call->name->toString() === 'collection';
            $fields = $this->resourceFields($class);
            if ($fields !== []) {
                return ['properties' => $fields, 'list' => $list];
            }
        }
        foreach ($this->finder->findInstanceOf($method['node'], Expr\MethodCall::class) as $call) {
            if (! $call->name instanceof Node\Identifier || $call->name->toString() !== 'json' || ! isset($call->args[0]) || ! $call->args[0]->value instanceof Expr\Array_) {
                continue;
            }
            foreach ($call->args[0]->value->items as $item) {
                if ($item?->key instanceof Node\Scalar\String_ && $item->key->value === 'data' && $item->value instanceof Expr\Array_) {
                    $fields = $this->arrayFields($item->value);
                    if ($fields !== []) {
                        return ['properties' => $fields, 'list' => false];
                    }
                }
            }
        }

        return null;
    }

    /** The first sentence of the action's doc comment, when it has one. */
    public function description(Route $route): ?string
    {
        $method = $this->actionMethod($route);
        $comment = $method === null ? false : $method['reflection']->getDocComment();
        if ($comment === false) {
            return null;
        }
        $text = trim((string) preg_replace(['#^/\*\*|\*/$#', '#^\s*\*\s?#m'], '', $comment));
        $text = trim((string) preg_replace('/\s+/', ' ', explode("\n\n", $text)[0]));
        $text = trim((string) preg_replace('/@\w+.*$/', '', $text));

        return $text === '' ? null : $text;
    }

    /**
     * Converts Laravel rules for one request into a JSON schema object; nested `a.b` and `a.*` keys become
     * properties and items.
     *
     * @param  array<string, list<string>>  $rules
     * @return array<string, mixed>
     */
    public function schemaFromRules(array $rules): array
    {
        $root = ['type' => 'object', 'properties' => []];
        foreach ($rules as $key => $list) {
            $segments = explode('.', $key);
            $node = &$root;
            foreach ($segments as $index => $segment) {
                $last = $index === count($segments) - 1;
                if ($segment === '*') {
                    $node['type'] = 'array';
                    $node['items'] ??= [];
                    $node = &$node['items'];
                } else {
                    if (($node['type'] ?? 'object') !== 'object') {
                        $node['type'] = 'object';
                    }
                    $node['properties'][$segment] ??= [];
                    if ($last && $this->isRequired($list)) {
                        $node['required'][] = $segment;
                    }
                    $node = &$node['properties'][$segment];
                }
                if ($last) {
                    $field = $this->fieldSchema($list);
                    if (isset($node['items']) || isset($node['properties'])) {
                        unset($field['type']);
                    }
                    $node = array_replace($node, $field);
                }
            }
            unset($node);
        }

        return $this->tidy($root);
    }

    /**
     * @param  list<string>  $rules
     * @return array<string, mixed>
     */
    public function fieldSchema(array $rules): array
    {
        $schema = [];
        $type = null;
        $bounds = [];
        $keyed = false;
        foreach ($rules as $rule) {
            [$name, $argument] = array_pad(explode(':', $rule, 2), 2, null);
            $arguments = $argument === null ? [] : str_getcsv($argument, ',', '"', '');
            match ($name) {
                'string', 'alpha_dash', 'alpha_num' => $type ??= 'string',
                'integer', 'digits_between' => $type = 'integer',
                'numeric', 'decimal' => $type ??= 'number',
                'boolean', 'accepted', 'declined' => $type = 'boolean',
                'array' => [$type, $keyed] = ['array', true],
                'list' => $type = 'array',
                'email' => [$type, $schema['format']] = ['string', 'email'],
                'url', 'active_url' => [$type, $schema['format']] = ['string', 'uri'],
                'uuid' => [$type, $schema['format']] = ['string', 'uuid'],
                'ip' => $type = 'string',
                'ipv4' => [$type, $schema['format']] = ['string', 'ipv4'],
                'ipv6' => [$type, $schema['format']] = ['string', 'ipv6'],
                'date', 'date_format' => [$type, $schema['format']] = ['string', 'date-time'],
                'timezone' => $type = 'string',
                'json' => $type = 'string',
                'password' => [$type, $schema['format']] = ['string', 'password'],
                'nullable' => $schema['nullable'] = true,
                'in' => $schema['enum'] = $arguments,
                'max' => $bounds['max'] = $arguments[0] ?? null,
                'min' => $bounds['min'] = $arguments[0] ?? null,
                'size' => $bounds['min'] = $bounds['max'] = $arguments[0] ?? null,
                'between' => [$bounds['min'], $bounds['max']] = array_pad($arguments, 2, null),
                'confirmed' => $schema['description'] = 'Send the same value again as the field name followed by `_confirmation`.',
                'distinct' => $schema['uniqueItems'] = true,
                default => null,
            };
        }
        if ($type === null && isset($schema['enum'])) {
            $type = 'string';
        }
        if ($type !== null) {
            $schema['type'] = $type;
        }
        if (isset($schema['enum']) && $type === 'integer') {
            $schema['enum'] = array_map('intval', $schema['enum']);
        }
        foreach (['min', 'max'] as $bound) {
            if (! is_numeric($bounds[$bound] ?? null)) {
                continue;
            }
            $value = $bounds[$bound] + 0;
            $key = match ($type) {
                'string' => $bound === 'min' ? 'minLength' : 'maxLength',
                'array' => $bound === 'min' ? 'minItems' : 'maxItems',
                'integer', 'number' => $bound === 'min' ? 'minimum' : 'maximum',
                default => null,
            };
            if ($key !== null) {
                $schema[$key] = $value;
            }
        }
        // Laravel's array rule also accepts a JSON object, so the contract allows both.
        if ($keyed && $type === 'array') {
            $schema['type'] = ['array', 'object'];
        }
        if (($schema['nullable'] ?? false) === true) {
            unset($schema['nullable']);
            if (isset($schema['type'])) {
                $schema['type'] = [...(array) $schema['type'], 'null'];
            }
            if (isset($schema['enum'])) {
                $schema['enum'][] = null;
            }
        }

        return $schema;
    }

    /** @param  list<string>  $rules */
    public function isRequired(array $rules): bool
    {
        return in_array('required', $rules, true) || in_array('present', $rules, true) || in_array('accepted', $rules, true);
    }

    /** @return array{reflection: ReflectionMethod, node: Stmt\ClassMethod, class: string}|null */
    private function actionMethod(Route $route): ?array
    {
        $action = $route->getActionName();
        if (! str_contains($action, '@') && class_exists($action)) {
            $action .= '@__invoke';
        }
        if (! str_contains($action, '@')) {
            return null;
        }
        [$class, $name] = explode('@', $action, 2);
        if (! class_exists($class) || ! method_exists($class, $name)) {
            return null;
        }
        $node = $this->methodNode($class, $name);

        return $node === null ? null : ['reflection' => new ReflectionMethod($class, $name), 'node' => $node, 'class' => $class];
    }

    private function methodNode(string $class, string $name): ?Stmt\ClassMethod
    {
        $reflection = new ReflectionMethod($class, $name);
        $file = $reflection->getFileName();
        $declaring = $reflection->getDeclaringClass()->getName();
        if ($file === false || ! str_starts_with($file, app_path())) {
            return null;
        }
        foreach ($this->finder->findInstanceOf($this->parse($file), Stmt\Class_::class) as $node) {
            if ($node->namespacedName?->toString() === $declaring) {
                return $node->getMethod($name);
            }
        }

        return null;
    }

    /** @return array<Node> */
    private function parse(string $file): array
    {
        if (! isset($this->files[$file])) {
            $statements = (new ParserFactory)->createForNewestSupportedVersion()->parse((string) file_get_contents($file)) ?? [];
            $traverser = new NodeTraverser(new NameResolver);
            $this->files[$file] = $traverser->traverse($statements);
        }

        return $this->files[$file];
    }

    /** @return array<string, list<string>> */
    private function rulesOfMethod(string $class, string $name): array
    {
        $node = method_exists($class, $name) ? $this->methodNode($class, $name) : null;
        if ($node === null) {
            return [];
        }
        foreach ($this->finder->findInstanceOf($node, Stmt\Return_::class) as $return) {
            if ($return->expr instanceof Expr\Array_) {
                return $this->rulesArray($return->expr, $class);
            }
        }

        return [];
    }

    /**
     * Rules from `$request->validate([...])`, `Validator::make($input, [...])`, and the `validate` method of a data
     * class the action calls, one level deep.
     *
     * @return array<string, list<string>>
     */
    private function rulesIn(Node $scope, string $class, int $depth): array
    {
        $rules = [];
        foreach ($this->finder->find($scope, fn (Node $node): bool => $node instanceof Expr\MethodCall || $node instanceof Expr\StaticCall) as $call) {
            if (! $call instanceof Expr\MethodCall && ! $call instanceof Expr\StaticCall) {
                continue;
            }
            $name = $call->name instanceof Node\Identifier ? $call->name->toString() : null;
            if ($call instanceof Expr\MethodCall && $name === 'validate' && isset($call->args[0])) {
                $rules += $this->rulesArgument($call->args[0]->value, $scope, $class);
            } elseif ($call instanceof Expr\StaticCall && $call->class instanceof Node\Name) {
                $target = $this->className($call->class, $class);
                if ($name === 'make' && $target === Validator::class && isset($call->args[1])) {
                    $rules += $this->rulesArgument($call->args[1]->value, $scope, $class);
                } elseif ($name === 'validate' && $depth > 0 && $target !== null && str_starts_with($target, 'App\\') && class_exists($target)) {
                    $node = $this->methodNode($target, 'validate');
                    if ($node !== null) {
                        $rules += $this->rulesIn($node, $target, $depth - 1);
                    }
                }
            }
        }

        return $rules;
    }

    /** @return array<string, list<string>> */
    private function rulesArgument(Expr $argument, Node $scope, string $class): array
    {
        if ($argument instanceof Expr\Variable && is_string($argument->name)) {
            foreach ($this->finder->findInstanceOf($scope, Expr\Assign::class) as $assign) {
                if ($assign->var instanceof Expr\Variable && $assign->var->name === $argument->name && $assign->expr instanceof Expr\Array_) {
                    return $this->rulesArray($assign->expr, $class);
                }
            }

            return [];
        }

        return $argument instanceof Expr\Array_ ? $this->rulesArray($argument, $class) : [];
    }

    /** @return array<string, list<string>> */
    private function rulesArray(Expr\Array_ $array, string $class): array
    {
        $rules = [];
        foreach ($array->items as $item) {
            $key = $item?->key === null ? null : $this->evaluate($item->key, $class);
            if (! is_string($key) || $key === '') {
                continue;
            }
            $value = $item->value;
            $parts = $value instanceof Expr\Array_ ? array_map(fn ($part) => $part?->value, $value->items) : [$value];
            $list = [];
            foreach (array_filter($parts) as $part) {
                if ($part instanceof Expr\StaticCall && $part->class instanceof Node\Name && $part->name instanceof Node\Identifier) {
                    $target = $this->className($part->class, $class);
                    $method = $part->name->toString();
                    if ($target === Rule::class && $method === 'in' && isset($part->args[0])) {
                        $values = $this->evaluate($part->args[0]->value, $class);
                        if (is_array($values)) {
                            $list[] = 'in:'.implode(',', array_map(fn ($entry): string => str_contains((string) $entry, ',') ? '"'.$entry.'"' : (string) $entry, $values));
                        }
                    } elseif ($target === Password::class) {
                        $list[] = 'password';
                    }

                    continue;
                }
                $evaluated = $this->evaluate($part, $class);
                if (is_string($evaluated)) {
                    array_push($list, ...explode('|', $evaluated));
                }
            }
            $rules[$key] = array_values(array_filter($list, fn (string $rule): bool => $rule !== ''));
        }

        return $rules;
    }

    /** A literal value, or null when the expression is computed at run time. */
    private function evaluate(Expr $expr, string $class): mixed
    {
        return match (true) {
            $expr instanceof Node\Scalar\String_, $expr instanceof Node\Scalar\Int_, $expr instanceof Node\Scalar\Float_ => $expr->value,
            $expr instanceof Expr\ConstFetch => match (strtolower($expr->name->toString())) {
                'true' => true, 'false' => false, 'null' => null, default => null,
            },
            $expr instanceof Expr\UnaryMinus => is_numeric($value = $this->evaluate($expr->expr, $class)) ? -$value : null,
            $expr instanceof Expr\BinaryOp\Concat => $this->concat($expr, $class),
            $expr instanceof Expr\Array_ => $this->arrayValue($expr, $class),
            $expr instanceof Expr\ClassConstFetch => $this->constantValue($expr, $class),
            $expr instanceof Expr\FuncCall => $this->functionValue($expr, $class),
            default => null,
        };
    }

    private function concat(Expr\BinaryOp\Concat $expr, string $class): ?string
    {
        $left = $this->evaluate($expr->left, $class);
        $right = $this->evaluate($expr->right, $class);

        return is_scalar($left) && is_scalar($right) ? $left.$right : null;
    }

    /** @return array<array-key, mixed>|null */
    private function arrayValue(Expr\Array_ $expr, string $class): ?array
    {
        $values = [];
        foreach ($expr->items as $item) {
            if ($item === null || $item->unpack) {
                return null;
            }
            $value = $this->evaluate($item->value, $class);
            if ($value === null) {
                return null;
            }
            if ($item->key === null) {
                $values[] = $value;
            } else {
                $key = $this->evaluate($item->key, $class);
                if (! is_int($key) && ! is_string($key)) {
                    return null;
                }
                $values[$key] = $value;
            }
        }

        return $values;
    }

    private function constantValue(Expr\ClassConstFetch $expr, string $class): mixed
    {
        if (! $expr->class instanceof Node\Name || ! $expr->name instanceof Node\Identifier) {
            return null;
        }
        $target = $this->className($expr->class, $class);
        if ($target === null || ! class_exists($target) && ! interface_exists($target)) {
            return null;
        }
        $reflection = new ReflectionClass($target);
        $name = $expr->name->toString();
        if (! $reflection->hasConstant($name)) {
            return null;
        }
        $value = $reflection->getConstant($name);

        return $value instanceof \UnitEnum ? null : $value;
    }

    private function functionValue(Expr\FuncCall $expr, string $class): mixed
    {
        $name = $expr->name instanceof Node\Name ? strtolower($expr->name->getLast()) : null;
        if ($name === null || ! in_array($name, self::ALLOWED_FUNCTIONS, true) || $name === 'array_map') {
            return null;
        }
        $arguments = [];
        foreach ($expr->args as $argument) {
            if (! $argument instanceof Node\Arg || $argument->unpack) {
                return null;
            }
            $value = $this->evaluate($argument->value, $class);
            if ($value === null) {
                return null;
            }
            $arguments[] = $value;
        }

        try {
            return $name(...$arguments);
        } catch (\Throwable) {
            return null;
        }
    }

    private function className(Node\Name $name, string $class): ?string
    {
        $value = $name->toString();
        if (in_array(strtolower($value), ['self', 'static'], true)) {
            return $class;
        }
        if (strtolower($value) === 'parent') {
            return get_parent_class($class) ?: null;
        }

        return $value;
    }

    /** @return array<string, array<string, mixed>> */
    private function resourceFields(string $class): array
    {
        $node = $this->methodNode($class, 'toArray');
        if ($node === null) {
            return [];
        }
        foreach ($this->finder->findInstanceOf($node, Stmt\Return_::class) as $return) {
            if ($return->expr instanceof Expr\Array_) {
                return $this->arrayFields($return->expr);
            }
        }

        return [];
    }

    /** @return array<string, array<string, mixed>> */
    private function arrayFields(Expr\Array_ $array): array
    {
        $fields = [];
        foreach ($array->items as $item) {
            if ($item === null || ! $item->key instanceof Node\Scalar\String_) {
                continue;
            }
            $fields[$item->key->value] = $this->valueSchema($item->value);
        }

        return $fields;
    }

    /** @return array<string, mixed> what an expression in a response shows, when its shape says so */
    private function valueSchema(Expr $value): array
    {
        $call = $value instanceof Expr\NullsafeMethodCall || $value instanceof Expr\MethodCall ? $value : null;
        if ($call !== null && $call->name instanceof Node\Identifier && in_array($call->name->toString(), ['toIso8601String', 'toIso8601ZuluString', 'toAtomString'], true)) {
            return ['type' => $value instanceof Expr\NullsafeMethodCall ? ['string', 'null'] : 'string', 'format' => 'date-time'];
        }

        return match (true) {
            $value instanceof Expr\Array_ => ($fields = $this->arrayFields($value)) === [] ? ['type' => 'array'] : ['type' => 'object', 'properties' => $fields],
            $value instanceof Expr\Cast\Bool_, $value instanceof Expr\BooleanNot, $value instanceof Expr\BinaryOp\Identical,
            $value instanceof Expr\BinaryOp\NotIdentical, $value instanceof Expr\Isset_ => ['type' => 'boolean'],
            $value instanceof Expr\Cast\Int_ => ['type' => 'integer'],
            $value instanceof Expr\Cast\Double => ['type' => 'number'],
            $value instanceof Expr\Cast\String_, $value instanceof Node\Scalar\String_, $value instanceof Node\Scalar\InterpolatedString => ['type' => 'string'],
            $value instanceof Expr\ConstFetch && in_array(strtolower($value->name->toString()), ['true', 'false'], true) => ['type' => 'boolean'],
            default => [],
        };
    }

    /**
     * @param  array<string, mixed>  $schema
     * @return array<string, mixed>
     */
    private function tidy(array $schema): array
    {
        if (isset($schema['properties'])) {
            if ($schema['properties'] === []) {
                unset($schema['properties']);
            } else {
                $schema['properties'] = array_map(fn (array $property): array => $this->tidy($property), $schema['properties']);
            }
        }
        if (isset($schema['items'])) {
            // `distinct` on the items of an array means the array holds no repeats.
            if (isset($schema['items']['uniqueItems'])) {
                $schema['uniqueItems'] = true;
                unset($schema['items']['uniqueItems']);
            }
            $schema['items'] = $this->tidy($schema['items']);
            if ($schema['items'] === []) {
                unset($schema['items']);
            }
        }
        if (isset($schema['required'])) {
            $schema['required'] = array_values(array_unique($schema['required']));
        }

        return $schema;
    }
}

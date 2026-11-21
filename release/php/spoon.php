<?php

// Spoon 0.0.0. Standalone interpreter. MIT License; see ../LICENSE.
declare(strict_types=1);

namespace Spoon;

const VERSION = '0.0.0';

class JSON5DecodeError extends \Exception
{
}
class SpoonError extends \Exception
{
    public array $locations = [];
    public function __construct(public string $name, public array $payload = [])
    {
        parent::__construct($name . (is_string($payload[0] ?? null) ? ': ' . $payload[0] : ''));
    }
    public function value(): ArrayValue
    {
        return new ArrayValue([$this->name, ...$this->payload]);
    }
}

function fail(string $name, mixed $message): never
{
    throw new SpoonError($name, [$message]);
}
function scalar_text(string $value): string
{
    if (preg_match('//u', $value) !== 1) {
        fail('ValueError', 'Invalid UTF-8 or unpaired Unicode surrogate');
    }
    return $value;
}

class ArrayValue implements \ArrayAccess, \Countable, \IteratorAggregate
{
    public ?array $constraint = null;
    public bool $locked = false;
    public ?TypeValue $typeObject = null;
    public function __construct(public array $items = [])
    {
    }
    public function count(): int
    {
        return count($this->items);
    }
    public function getIterator(): \Traversable
    {
        yield from $this->items;
    }
    public function offsetExists(mixed $offset): bool
    {
        return array_key_exists($offset, $this->items);
    }
    public function offsetGet(mixed $offset): mixed
    {
        return $this->items[$offset];
    }
    public function offsetSet(mixed $offset, mixed $value): void
    {
        if ($offset === null) {
            $this->items[] = $value;
        } else {
            $this->items[$offset] = $value;
        }
    }
    public function offsetUnset(mixed $offset): void
    {
        array_splice($this->items, $offset, 1);
    }
}

class ObjectValue implements \ArrayAccess, \Countable, \IteratorAggregate
{
    // A prefix prevents PHP from coercing a numeric string key into an integer.
    private array $entries = [];
    public ?array $constraint = null;
    public bool $locked = false;
    public ?TypeValue $typeObject = null;
    public function __construct(iterable $items = [])
    {
        foreach ($items as $key => $value) {
            $this[(string)$key] = $value;
        }
    }
    public function count(): int
    {
        return count($this->entries);
    }
    public function has(string $key): bool
    {
        return array_key_exists("k" . $key, $this->entries);
    }
    public function get(string $key, mixed $default = null): mixed
    {
        return $this->has($key) ? $this->entries['k' . $key] : $default;
    }
    public function keys(): array
    {
        return array_map(static fn (string $key): string => substr($key, 1), array_keys($this->entries));
    }
    public function values(): array
    {
        return array_values($this->entries);
    }
    public function clear(): void
    {
        $this->entries = [];
    }
    public function replace(ObjectValue $other): void
    {
        $this->entries = $other->entries;
    }
    public function getIterator(): \Traversable
    {
        foreach ($this->entries as $key => $value) {
            yield substr($key, 1) => $value;
        }
    }
    public function offsetExists(mixed $offset): bool
    {
        return is_string($offset) && $this->has($offset);
    }
    public function offsetGet(mixed $offset): mixed
    {
        if (!is_string($offset)) {
            fail('TypeError', 'Object keys must be strings');
        }
        if (!$this->has($offset)) {
            fail('KeyError', $offset);
        }
        return $this->entries['k' . $offset];
    }
    public function offsetSet(mixed $offset, mixed $value): void
    {
        if (!is_string($offset)) {
            fail('TypeError', 'Object keys must be strings');
        }
        $this->entries['k' . scalar_text($offset)] = $value;
    }
    public function offsetUnset(mixed $offset): void
    {
        unset($this->entries['k' . $offset]);
    }
}

class BinaryValue
{
    public function __construct(public string $bytes = '')
    {
    }
}
class NativeValue
{
    public function __construct(public mixed $value)
    {
    }
}
class Instance
{
    public function __construct(public TypeValue $typeObject, public mixed $payload = null)
    {
    }
}
class TypeValue
{
    public ObjectValue $members;
    public array $operations = [];
    public ?TypeValue $base = null;
    public bool $builtin = false;
    public bool $locked = false;
    public ?string $moduleName = null;
    public function __construct(public string $name)
    {
        $this->members = new ObjectValue();
    }
    public function root(): TypeValue
    {
        return $this->builtin || $this->base === null ? $this : $this->base->root();
    }
}

class Document
{
    public mixed $value = null;
    public \SplObjectStorage $spans;
    public function __construct(public string $source, public string $label = '<source>')
    {
        $this->spans = new \SplObjectStorage();
    }
    public function mark(mixed $value, int $first, int $last): mixed
    {
        if ($value instanceof ArrayValue || $value instanceof ObjectValue) {
            $this->spans[$value] = [$first, $last];
        }
        return $value;
    }
    public function report(int $first, int $last): string
    {
        $before = substr($this->source, 0, $first);
        $line = substr_count($before, "\n") + 1;
        $start = strrpos($before, "\n");
        $column = mb_strlen(str_replace("\t", '    ', substr($before, $start === false ? 0 : $start + 1)), 'UTF-8');
        $excerpt = explode("\n", substr($this->source, $start === false ? 0 : $start + 1), 2)[0];
        $excerpt = str_replace("\t", '    ', $excerpt);
        $left = max(0, $column - 29);
        return $this->label . ' line ' . $line . ', column ' . ($column + 1) . "\n  " . mb_substr($excerpt, $left, 77, 'UTF-8') . "\n  " . str_repeat(' ', $column - $left) . str_repeat('~', min(max(1, $last - $first), 77));
    }
    public function error(string $message, int $offset): never
    {
        throw new JSON5DecodeError($message . "\n" . $this->report($offset, $offset + 1));
    }
}
class Token
{
    public function __construct(public mixed $value, public int $first, public int $last, public string $kind)
    {
    }
}

class Reader
{
    private const NUMBER = '/\G[+-]?(?:0[xX][\da-fA-F]+|(?:\d+\.\d*|\.\d+|\d+)(?:[eE][+-]?\d+)?)/A';
    private const SYMBOLS = '!%&*+.-/:<=>?@^|~';
    private const OPENING = ['(' => ')', '[' => ']', '{' => '}'];
    private const ESCAPES = ['b' => "\x08", 'f' => "\x0c", 'n' => "\n", 'r' => "\r", 't' => "\t", 'v' => "\x0b", '0' => "\0"];
    private Document $document;
    private int $position = 0;
    private int $index = 0;
    private array $tokens = [];
    public function __construct(string $source, string $label = '<source>')
    {
        if (preg_match('//u', $source) !== 1) {
            throw new JSON5DecodeError('Invalid Unicode source');
        }
        $this->document = new Document($source, $label);
    }
    private function character(?int $position = null): ?string
    {
        $position ??= $this->position;
        if ($position >= strlen($this->document->source)) {
            return null;
        }
        $byte = ord($this->document->source[$position]);
        $size = $byte < 0x80 ? 1 : ($byte < 0xe0 ? 2 : ($byte < 0xf0 ? 3 : 4));
        return substr($this->document->source, $position, $size);
    }
    private function takeCharacter(): ?string
    {
        $char = $this->character();
        if ($char !== null) {
            $this->position += strlen($char);
        }
        return $char;
    }
    private function scan(string $pattern): ?string
    {
        if (preg_match($pattern, $this->document->source, $match, 0, $this->position) === 1) {
            $this->position += strlen($match[0]);
            return $match[0];
        }
        return null;
    }
    private static function identifierStart(?string $char): bool
    {
        return $char !== null && preg_match('/\A[$_\p{ID_Start}]\z/u', $char) === 1;
    }
    private static function identifierPart(?string $char): bool
    {
        return $char !== null && preg_match('/\A[$\x{200c}\x{200d}\p{ID_Continue}]\z/u', $char) === 1;
    }
    private static function space(?string $char): bool
    {
        return $char !== null && preg_match('/\A[\s\x{feff}]\z/u', $char) === 1;
    }
    private function string(): string
    {
        $quote = $this->takeCharacter();
        $result = '';
        while (($char = $this->takeCharacter()) !== null) {
            if ($char === $quote) {
                if ($quote === '`' && $this->character() === '`') {
                    $this->takeCharacter();
                    $result .= '`';
                    continue;
                }
                return $result;
            }
            if ($quote === '`') {
                $result .= $char;
                continue;
            }
            if ($char === "\n" || $char === "\r") {
                $this->document->error('Unterminated string', $this->position - 1);
            }
            if ($char !== '\\') {
                $result .= $char;
                continue;
            }
            $char = $this->takeCharacter();
            if ($char === null) {
                break;
            }
            if ($char === 'x' || $char === 'u') {
                $size = $char === 'x' ? 2 : 4;
                $digits = $this->scan('/\G[\da-fA-F]{' . $size . '}/A');
                if ($digits === null) {
                    $this->document->error('Invalid escape', $this->position);
                }
                $point = hexdec($digits);
                if ($point >= 0xd800 && $point <= 0xdbff) {
                    $tail = $this->scan('/\G\\\\u[dD][c-fC-F][\da-fA-F]{2}/A');
                    if ($tail === null) {
                        $this->document->error('Unpaired Unicode surrogate', $this->position);
                    }
                    $point = 0x10000 + (($point - 0xd800) << 10) + hexdec(substr($tail, 2)) - 0xdc00;
                } elseif ($point >= 0xdc00 && $point <= 0xdfff) {
                    $this->document->error('Unpaired Unicode surrogate', $this->position);
                }
                $result .= mb_chr($point, 'UTF-8');
            } elseif ($char === "\r") {
                if ($this->character() === "\n") {
                    $this->takeCharacter();
                }
            } elseif ($char !== "\n") {
                $result .= self::ESCAPES[$char] ?? $char;
            }
        }
        $this->document->error('Unterminated string', $this->position);
    }
    private function special(): ?string
    {
        $tail = substr($this->document->source, $this->position, 16);
        if (preg_match('/\A[+-](?:Infinity|NaN)/', $tail, $match) !== 1) {
            return null;
        }
        $after = $this->character($this->position + strlen($match[0]));
        if (self::identifierPart($after)) {
            return null;
        }
        $this->position += strlen($match[0]);
        return $match[0];
    }
    private function lex(): void
    {
        $literals = ['null' => null, 'true' => true, 'false' => false, 'Infinity' => INF, 'NaN' => NAN];
        $source = $this->document->source;
        while (($char = $this->character()) !== null) {
            if (self::space($char)) {
                $this->takeCharacter();
                continue;
            }
            if (substr($source, $this->position, 2) === '//') {
                $end = strpos($source, "\n", $this->position + 2);
                $this->position = $end === false ? strlen($source) : $end;
                continue;
            }
            if (substr($source, $this->position, 2) === '/*') {
                $end = strpos($source, '*/', $this->position + 2);
                if ($end === false) {
                    $this->document->error('Unterminated comment', $this->position);
                }
                $this->position = $end + 2;
                continue;
            }
            $first = $this->position;
            $kind = 'value';
            if (in_array($char, ['"', "'", '`'], true)) {
                $value = $this->string();
                $kind = 'string';
            } elseif (str_contains('()[]{},;', $char)) {
                $value = $this->takeCharacter();
                $kind = 'punct';
            } else {
                $previous = $this->tokens[count($this->tokens) - 1] ?? null;
                $adjacent = $previous !== null && $previous->last === $first && (in_array($previous->kind, ['value', 'identifier', 'string'], true) || $previous->kind === 'punct' && str_contains(')]}', $previous->value));
                $signOperator = in_array($char, ['+', '-'], true) && $adjacent;
                $before = $first === 0 ? null : mb_substr(substr($source, 0, $first), -1, 1, 'UTF-8');
                $boundary = $first === 0 || self::space($before) || str_contains('([{,;', $before ?? "\0");
                $special = !$signOperator ? $this->special() : null;
                $number = null;
                if ($special === null && (ctype_digit($char) || in_array($char, ['+', '-'], true) && !$signOperator || $char === '.' && ($boundary || $previous !== null && $previous->kind === 'symbol' && in_array($previous->value, ['+', '-'], true)))) {
                    $number = $this->scan(self::NUMBER);
                }
                if ($special !== null) {
                    $value = str_contains($special, 'NaN') ? NAN : (str_starts_with($special, '-') ? -INF : INF);
                } elseif ($number !== null) {
                    if (str_ends_with($number, '.') && ($next = $this->character()) !== null && !self::space($next) && !str_contains(',;)]}', $next)) {
                        $number = substr($number, 0, -1);
                        $this->position--;
                    }
                    if (self::identifierStart($this->character())) {
                        $this->document->error('Number adjacent to identifier', $this->position);
                    }
                    $value = preg_match('/\A[+-]?0x/i', $number) === 1 ? hexdec(substr(ltrim($number, '+-'), 2)) * (str_starts_with($number, '-') ? -1 : 1) : 0 + $number;
                } elseif (self::identifierStart($char)) {
                    $word = $this->takeCharacter();
                    while (self::identifierPart($this->character())) {
                        $word .= $this->takeCharacter();
                    }
                    $value = array_key_exists($word, $literals) ? $literals[$word] : $word;
                    $kind = 'identifier';
                } elseif (str_contains(self::SYMBOLS, $char)) {
                    $word = $this->takeCharacter();
                    while (!$signOperator && ($next = $this->character()) !== null && str_contains(self::SYMBOLS, $next)) {
                        if (in_array($next, ['+', '-'], true) && (preg_match(self::NUMBER, $source, $unused, 0, $this->position) === 1 || preg_match('/\A[+-](?:Infinity|NaN)/', substr($source, $this->position, 10)) === 1)) {
                            break;
                        }
                        $word .= $this->takeCharacter();
                    }
                    $value = $word;
                    $kind = 'symbol';
                } else {
                    $value = '';
                    while (($next = $this->character()) !== null && !self::space($next) && preg_match('/\A\p{Cc}\z/u', $next) !== 1 && !str_contains(self::SYMBOLS . "\"'`()[]{},;", $next)) {
                        $value .= $this->takeCharacter();
                    }
                    if ($value === '') {
                        $this->document->error('Unexpected character', $first);
                    }
                    $kind = 'string';
                }
            }
            $this->tokens[] = new Token($value, $first, $this->position, $kind);
        }
        $this->tokens[] = new Token(null, $this->position, $this->position, 'eof');
    }
    private function value(bool $code = false): mixed
    {
        $token = $this->tokens[$this->index];
        if ($token->kind === 'punct' && array_key_exists($token->value, self::OPENING)) {
            return $this->container();
        }
        if ($token->kind === 'eof' || $token->kind === 'punct') {
            $this->document->error('Expected value', $token->first);
        }
        if (!$code && in_array($token->kind, ['identifier', 'symbol'], true) && is_string($token->value)) {
            $this->document->error('Expected JSON value', $token->first);
        }
        $this->index++;
        return $token->value;
    }
    private function segment(array $values, int $first, int $last, bool $comma, bool $wrap): mixed
    {
        return count($values) === 1 && !$comma && !$wrap ? $values[0] : $this->document->mark(new ArrayValue($values), $first, $last);
    }
    private function objectPair(): array
    {
        $token = $this->tokens[$this->index];
        $key = $token->kind === 'identifier' ? substr($this->document->source, $token->first, $token->last - $token->first) : $token->value;
        if (!in_array($token->kind, ['identifier', 'string'], true) || !is_string($key)) {
            $this->document->error('Expected object key', $token->first);
        }
        $this->index++;
        $colon = $this->tokens[$this->index];
        if ($colon->kind !== 'symbol' || $colon->value !== ':') {
            $this->document->error('Expected object colon', $colon->first);
        }
        $this->index++;
        return [$key, $this->value()];
    }
    private function container(): mixed
    {
        $opening = $this->tokens[$this->index++];
        $closing = self::OPENING[$opening->value];
        $bodyStart = $this->index;
        $depth = 0;
        $separated = false;
        for ($i = $bodyStart; $i < count($this->tokens); $i++) {
            $token = $this->tokens[$i];
            if ($token->kind !== 'punct') {
                continue;
            }
            if (array_key_exists($token->value, self::OPENING)) {
                $depth++;
            } elseif (str_contains(')]}', $token->value)) {
                if ($depth === 0) {
                    break;
                } $depth--;
            } elseif ($token->value === ';' && $depth === 0) {
                $separated = true;
                break;
            }
        }
        if ($opening->value === '{' && !$separated) {
            $result = null;
            try {
                [$key, $item] = $this->objectPair();
                $result = new ObjectValue();
                $result[$key] = $item;
            } catch (JSON5DecodeError) {
                $this->index = $bodyStart;
            }
            if ($result !== null) {
                while (true) {
                    $token = $this->tokens[$this->index];
                    if ($token->kind === 'punct' && $token->value === $closing) {
                        $this->index++;
                        return $this->document->mark($result, $opening->first, $token->last);
                    }
                    if ($token->kind !== 'punct' || $token->value !== ',') {
                        $this->document->error('Expected object comma', $token->first);
                    }
                    $this->index++;
                    $token = $this->tokens[$this->index];
                    if ($token->kind === 'punct' && $token->value === $closing) {
                        $this->index++;
                        return $this->document->mark($result, $opening->first, $token->last);
                    }
                    [$key, $item] = $this->objectPair();
                    $result[$key] = $item;
                }
            }
        }
        $values = [];
        $segments = [];
        $comma = false;
        $hasSeparator = false;
        $firstToken = $this->tokens[$this->index];
        $segmentStart = $firstToken->first;
        while (true) {
            $token = $this->tokens[$this->index];
            if ($token->kind === 'eof') {
                $this->document->error('Unclosed container', $opening->first);
            }
            if ($token->kind === 'punct' && str_contains(')]}', $token->value)) {
                if ($token->value !== $closing) {
                    $this->document->error('Mismatched delimiter', $token->first);
                }
                $this->index++;
                if ($hasSeparator) {
                    if ($values !== []) {
                        $segments[] = $this->segment($values, $segmentStart, $token->first, $comma, in_array($firstToken->kind, ['identifier', 'symbol'], true) && is_string($values[0]));
                    }
                    $result = new ArrayValue($segments);
                } else {
                    $result = $values === [] && $opening->value === '{' ? new ObjectValue() : new ArrayValue($values);
                }
                return $this->document->mark($result, $opening->first, $token->last);
            }
            if ($token->kind === 'punct' && $token->value === ';') {
                if ($values !== []) {
                    $segments[] = $this->segment($values, $segmentStart, $token->first, $comma, $hasSeparator && in_array($firstToken->kind, ['identifier', 'symbol'], true) && is_string($values[0]));
                }
                $hasSeparator = true;
                $values = [];
                $comma = false;
                $this->index++;
                $firstToken = $this->tokens[$this->index];
                $segmentStart = $firstToken->first;
            } elseif ($token->kind === 'punct' && $token->value === ',') {
                if ($values === [] || $comma) {
                    $this->document->error('Unexpected comma', $token->first);
                }
                $comma = true;
                $this->index++;
            } else {
                $values[] = $this->value(true);
                $comma = false;
            }
        }
    }
    public function read(): Document
    {
        $this->lex();
        $values = [];
        $segments = [];
        $comma = false;
        $hasSeparator = false;
        $first = $this->tokens[$this->index];
        while (true) {
            $token = $this->tokens[$this->index];
            if ($token->kind === 'eof' || $token->kind === 'punct' && $token->value === ';') {
                if ($values !== []) {
                    $segments[] = $this->segment($values, $first->first, $token->first, $comma, $hasSeparator && in_array($first->kind, ['identifier', 'symbol'], true) && is_string($values[0]));
                }
                if ($token->kind === 'eof' && $segments === [] && !$hasSeparator) {
                    $this->document->error('Empty source', $token->first);
                }
                if ($token->kind === 'eof') {
                    break;
                }
                $this->index++;
                $hasSeparator = true;
                $values = [];
                $comma = false;
                $first = $this->tokens[$this->index];
            } elseif ($token->kind === 'punct' && $token->value === ',') {
                if ($values === [] || $comma) {
                    $this->document->error('Unexpected comma', $token->first);
                }
                $comma = true;
                $this->index++;
            } else {
                $values[] = $this->value(true);
                $comma = false;
            }
        }
        $this->document->value = count($segments) === 1 ? $segments[0] : $this->document->mark(new ArrayValue($segments), 0, strlen($this->document->source));
        return $this->document;
    }
}
function loads(string $source, string $label = '<source>'): mixed
{
    return (new Reader($source, $label))->read()->value;
}

class ParseError extends \Exception
{
    public function __construct(string $message, public int $index = 0)
    {
        parent::__construct($message . ' (index ' . $index . ')');
    }
}
class Node
{
    public function __construct(public string $kind, public array $fields = [])
    {
    }
    public function __get(string $name): mixed
    {
        if (!array_key_exists($name, $this->fields)) {
            throw new \LogicException('Unknown AST field: ' . $name);
        }
        return $this->fields[$name];
    }
}
class TypeSpec
{
    public function __construct(public mixed $head, public array $children = [])
    {
    }
}
class Parameter
{
    public function __construct(public string $name, public array $types = [], public bool $hasDefault = false, public mixed $default = null, public ?string $option = null)
    {
    }
}
function ast(string $kind, mixed ...$fields): Node
{
    return new Node($kind, $fields);
}
function token_in(mixed $token, array $choices): bool
{
    return is_string($token) && in_array($token, $choices, true);
}

class Parser
{
    public const GROUPS = [
        ['='], ['@', '@*', '@@', '@@*'], ['=>', '=>>'], ['??'], ['?'], [],
        ['||'], ['&&'], ['!'],
        ['<', '<=', '>=', '>', '!=', '==', '<=>', 'is', 'is_not', 'in', 'not_in', '?.', '?..', '?...', 'is_a'],
        ['|', '^'], ['&'], ['<<', '>>'], ['+', '-'], ['*', '/', ':/', ':%', '%'],
        ['each', 'map', 'filter'], ['**'], ['~'], []
    ];
    public const PREFIX = ['!', '~'];
    public const COMPARISONS = ['<', '<=', '>', '>=', '==', '!='];
    public const SCOPES = ['.', '..', '...'];
    public const DEFAULT_TYPES = ['null', 'boolean', 'number', 'string', 'array', 'object', 'binary', 'function', 'type', 'namespace', 'iterator', 'stream', 'native'];
    private static ?array $precedence = null;
    public array $tokens;
    public int $index = 0;
    public array $typeNames;
    public function __construct(mixed $tokens, ?array $typeNames = null)
    {
        if (!is_array($tokens) && !$tokens instanceof ArrayValue) {
            throw new ParseError('Expected a token array');
        }
        $this->tokens = $tokens instanceof ArrayValue ? $tokens->items : $tokens;
        $this->typeNames = array_values(array_unique([...($typeNames ?? self::DEFAULT_TYPES), 'any', 'const', 'frozen', 'auto']));
    }
    public static function precedence(): array
    {
        if (self::$precedence === null) {
            self::$precedence = [];
            foreach (self::GROUPS as $index => $group) {
                foreach ($group as $operator) {
                    self::$precedence[$operator] = $index + 1;
                }
            }
        }
        return self::$precedence;
    }
    public static function operators(): array
    {
        return [...array_keys(self::precedence()), 'def', ':', '::'];
    }
    public function error(string $message): never
    {
        throw new ParseError($message, $this->index);
    }
    public function peek(): mixed
    {
        return $this->tokens[$this->index] ?? null;
    }
    public function atEnd(): bool
    {
        return $this->index >= count($this->tokens);
    }
    public function take(): mixed
    {
        if ($this->atEnd()) {
            $this->error('Missing value');
        }
        return $this->tokens[$this->index++];
    }
    private function syntaxOperator(mixed $token): bool
    {
        return token_in($token, ['~', '^']) && is_string($this->tokens[$this->index + 1] ?? null);
    }
    private static function nodeKind(mixed $value, string ...$kinds): bool
    {
        return $value instanceof Node && in_array($value->kind, $kinds, true);
    }
    private function typeItems(mixed $items): array
    {
        $items = $items instanceof ArrayValue ? $items->items : $items;
        if (!is_array($items) || $items === []) {
            $this->error('Empty type list');
        }
        foreach ($items as $item) {
            if (!is_string($item) && !$item instanceof ArrayValue) {
                $this->error('Expected type name or command');
            }
        }
        return array_map(static fn (mixed $item): TypeSpec => new TypeSpec($item), $items);
    }
    public function types(bool $body = false): array
    {
        $result = [];
        while ($this->peek() === ':') {
            $this->take();
            $group = $this->typeItems([$this->take()]);
            $children = null;
            while ($this->peek() instanceof ArrayValue && (!$body || ($this->tokens[$this->index + 1] ?? null) instanceof ArrayValue)) {
                $nested = $this->typeItems($this->take());
                foreach ($children ?? $group as $spec) {
                    array_push($spec->children, ...$nested);
                }
                $children = $nested;
            }
            array_push($result, ...$group);
        }
        return $result;
    }
    public function path(Node $root): Node
    {
        $steps = [];
        while (!$this->atEnd()) {
            $token = $this->peek();
            $namedScope = self::nodeKind($root, 'name') && token_in($root->value, ['local', 'outer', 'global']) && $steps === [];
            if (!$namedScope && (token_in($token, self::operators()) || $this->syntaxOperator($token))) {
                break;
            }
            if (!$namedScope && ($token instanceof ArrayValue || $token instanceof ObjectValue)) {
                break;
            }
            $mode = '';
            if (token_in($token, self::SCOPES)) {
                $mode = $this->take();
                if ($this->atEnd() || token_in($this->peek(), self::SCOPES)) {
                    $this->error('Missing member after scope');
                }
            }
            $steps[] = [$mode, $this->take()];
        }
        return ast('path', root: $root, steps: $steps, types: $this->types());
    }
    public function finish(): void
    {
        if (!$this->atEnd()) {
            $this->error('Unexpected token');
        }
    }
    public function command(): Node
    {
        $head = $this->peek();
        if ($head === ':' || $head === '::') {
            $this->take();
            $tree = $head === ':' && token_in($this->peek(), self::operators())
                ? $this->expression()
                : $this->expression(left: $this->path(ast('value', source: $this->take(), quoted: $head === '::')));
        } elseif (token_in($head, self::SCOPES)) {
            $tree = $this->expression(left: $this->path(ast('previous')));
        } elseif (!token_in($head, self::operators()) && !$this->syntaxOperator($head)) {
            $tree = $this->expression(left: $this->path(ast('name', value: $this->take())));
        } else {
            $tree = $this->expression(seed: ast('previous'));
        }
        $this->finish();
        return $tree;
    }
    private function rawTail(int $precedence, bool $stopColon): array
    {
        $result = [];
        while (!$this->atEnd()) {
            $token = $this->peek();
            if ($token === ':' && $stopColon) {
                break;
            }
            if (is_string($token) && isset(self::precedence()[$token]) && self::precedence()[$token] < $precedence) {
                break;
            }
            $result[] = $this->take();
        }
        return $result;
    }
    private function callArguments(): array
    {
        $arguments = array_slice($this->tokens, $this->index);
        $this->index = count($this->tokens);
        return $arguments;
    }
    private function definition(): Node
    {
        $parameters = parse_parameters($this->take(), $this->typeNames);
        $returnTypes = $this->types(true);
        $code = $this->take();
        if (!$code instanceof ArrayValue) {
            $this->error('Function body must be a code array');
        }
        return ast('definition', parameters: $parameters, return_types: $returnTypes, code: $code);
    }
    public function expression(int $minimum = 0, bool $stopColon = false, ?Node $left = null, ?Node $seed = null, bool $deferPostfix = false): Node
    {
        $precedence = self::precedence();
        if ($left === null) {
            $token = $this->peek();
            if ($this->atEnd()) {
                $this->error('Missing expression');
            }
            if ($this->syntaxOperator($token) && $token === '~') {
                $this->take();
                $name = $this->take();
                $left = ast('syntax_call', name: $name, operand: $this->expression($precedence['~'], $stopColon));
            } elseif (token_in($token, self::PREFIX)) {
                $this->take();
                $left = ast('unary', operator: $token, operand: $this->expression($precedence[$token], $stopColon));
            } elseif ($token === 'def') {
                $this->take();
                $left = $this->definition();
            } elseif (token_in($token, self::operators()) || $this->syntaxOperator($token)) {
                if ($seed === null || $token === ':') {
                    $this->error('Operator requires an operand');
                }
                $left = $seed;
            } else {
                $left = ast('value', source: $this->take(), quoted: false);
            }
        }
        while (!$this->atEnd()) {
            $operator = $this->peek();
            if ($operator === ':' && $stopColon) {
                break;
            }
            if ($this->syntaxOperator($operator) && $operator === '^') {
                if ($precedence['^'] < $minimum || $deferPostfix && $precedence['^'] === $minimum) {
                    break;
                }
                $this->take();
                $left = ast('syntax_call', name: $this->take(), operand: $left);
                continue;
            }
            if ($operator instanceof ArrayValue || $operator instanceof ObjectValue) {
                $left = ast('call', receiver: $left, arguments: [$this->take()], apply: false, direct: true);
                continue;
            }
            if (token_in($operator, self::SCOPES) || ((self::nodeKind($left, 'path', 'call') || self::nodeKind($left, 'value') && is_string($left->source)) && !token_in($operator, self::operators()))) {
                $left = $this->path($left);
                continue;
            }
            if (!is_string($operator) || !array_key_exists($operator, $precedence)) {
                $this->error('Expected operator');
            }
            $rank = $precedence[$operator];
            if ($rank < $minimum) {
                break;
            }
            $this->take();
            switch ($operator) {
                case '=':
                    if (!self::nodeKind($left, 'path')) {
                        $this->error('Assignment requires a reference');
                    }
                    $reuse = $this->syntaxOperator($this->peek()) && $this->peek() === '^' || token_in($this->peek(), array_values(array_diff(self::operators(), [...self::PREFIX, 'def', ':', '::'])));
                    $right = $this->expression($rank, $stopColon, seed: ast('left_value'));
                    $left = ast('assignment', target: $left, value: $right, reuse: $reuse);
                    break;
                case '=>': $left = ast('right_assignment', value: $left, target: parse_target($this->take(), $this->typeNames));
                    break;
                case '=>>': $left = ast('expansion', value: $left, parameters: parse_parameters($this->take(), $this->typeNames));
                    break;
                case 'each': case 'map': case 'filter':
                    $mode = $this->take();
                    if ($mode !== '=>' && $mode !== '=>>') {
                        $this->error('Loop operator requires => or =>>');
                    }
                    $target = $mode === '=>' ? parse_target($this->take(), $this->typeNames) : parse_parameters($this->take(), $this->typeNames);
                    $code = $this->take();
                    if (!$code instanceof ArrayValue) {
                        $this->error('Expected loop code');
                    }
                    $left = ast('loop', operator: $operator, source: $left, mode: $mode, target: $target, code: $code);
                    break;
                case '?':
                    $yes = $this->expression($rank, true);
                    if ($this->take() !== ':') {
                        $this->error('Missing : in conditional');
                    }
                    $left = ast('choice', condition: $left, yes: $yes, no: $this->expression($rank, $stopColon));
                    break;
                case '@@': case '@@*':
                    $target = $this->take();
                    if ((!is_string($target) && !$target instanceof ArrayValue) || is_string($target) && (token_in($target, [...self::operators(), ...self::SCOPES]) || str_contains($target, '.'))) {
                        $this->error('Expected a method name or function command');
                    }
                    $left = ast('receiver_call', receiver: $left, target: $target, arguments: $this->callArguments(), apply: $operator === '@@*');
                    break;
                case '@': case '@*': $left = ast('call', receiver: $left, arguments: $this->callArguments(), apply: $operator === '@*', direct: false);
                    break;
                case '??': $left = parse_branches($this->rawTail($rank, $stopColon), $left);
                    break;
                case 'is_a':
                    if (token_in($this->peek(), [':', '::']) || $this->peek() instanceof ArrayValue && token_in($this->peek()->items[0] ?? null, [':', '::'])) {
                        $this->error('is_a requires evaluated type values');
                    }
                    $left = ast('type_check', value: $left, types: $this->expression($rank + 1, $stopColon));
                    break;
                case '<': case '<=': case '>': case '>=': case '==': case '!=':
                    if (self::nodeKind($left, 'binary') && $left->operator === '<=>') {
                        $this->error('Parenthesize a spaceship comparison');
                    }
                    $operands = [$left, $this->expression($rank + 1, $stopColon)];
                    $operators = [$operator];
                    while (token_in($this->peek(), self::COMPARISONS)) {
                        $operators[] = $this->take();
                        $operands[] = $this->expression($rank + 1, $stopColon);
                    }
                    $left = ast('comparison', operands: $operands, operators: $operators);
                    break;
                case '<=>':
                    if (self::nodeKind($left, 'comparison') || self::nodeKind($left, 'binary') && $left->operator === '<=>') {
                        $this->error('Parenthesize a spaceship comparison');
                    }
                    $left = ast('binary', operator: $operator, left: $left, right: $this->expression($rank + 1, $stopColon));
                    break;
                case '!': case '~': $this->error('Prefix operator after a value');
                    // no break
                default: $left = ast('binary', operator: $operator, left: $left, right: $this->expression($rank, $stopColon, deferPostfix: true));
            }
        }
        return $left;
    }
}

function parse_target(mixed $tokens, ?array $typeNames = null): Node
{
    $parser = new Parser($tokens, $typeNames);
    $name = $parser->take();
    if (!is_string($name)) {
        $parser->error('Expected a variable name');
    }
    $target = $parser->path(ast('name', value: $name));
    $parser->finish();
    return $target;
}
function parse_parameters(mixed $tokens, ?array $typeNames = null): array
{
    $parser = new Parser($tokens, $typeNames);
    $result = [];
    $names = [];
    $state = null;
    while (!$parser->atEnd()) {
        $option = token_in($parser->peek(), ['*', '**']) ? $parser->take() : null;
        $name = $parser->take();
        if (!is_string($name) || token_in($name, [...Parser::operators(), ...Parser::SCOPES])) {
            $parser->error('Expected a parameter name');
        }
        if (isset($names['k' . $name])) {
            $parser->error('Duplicate parameter: ' . $name);
        }
        if ($state === '**' || $state === '*' && $option !== '**') {
            $parser->error('Invalid variadic parameter order');
        }
        $names['k' . $name] = true;
        $types = $parser->types();
        $hasDefault = $parser->peek() === '=';
        $default = null;
        if ($hasDefault) {
            $parser->take();
            $default = $parser->take();
        }
        $result[] = new Parameter($name, $types, $hasDefault, $default, $option);
        if ($option !== null) {
            $state = $option;
        }
    }
    return $result;
}
function parse_branches(mixed $tokens, ?Node $initial = null): Node
{
    $parser = new Parser($tokens);
    $branches = [];
    $condition = $initial;
    while (true) {
        if ($condition === null) {
            $expressionParser = new Parser($parser->take());
            $condition = $expressionParser->expression(seed: ast('previous'));
            $expressionParser->finish();
        }
        $code = $parser->take();
        if (!$code instanceof ArrayValue) {
            $parser->error('Expected branch code');
        }
        $branches[] = [$condition, $code];
        if ($parser->atEnd()) {
            break;
        }
        $marker = $parser->take();
        if ($marker === 'else') {
            $code = $parser->take();
            if (!$code instanceof ArrayValue) {
                $parser->error('Expected branch code');
            }
            $branches[] = [ast('value', source: true, quoted: false), $code];
            $parser->finish();
            break;
        }
        if ($marker !== 'elif') {
            $parser->error('Expected elif or else');
        }
        $condition = null;
    }
    return ast('branches', branches: $branches);
}

class NamespaceValue
{
    public ObjectValue $values;
    public ObjectValue $constraints;
    public ?ObjectValue $builtinValues = null;
    public bool $locked = false;
    public ?TypeValue $typeObject = null;
    public ?Document $document = null;
    public ?string $location = null;
    public ?Interpreter $interpreter = null;
    public function __construct(public ?NamespaceValue $parent = null)
    {
        $this->values = new ObjectValue();
        $this->constraints = new ObjectValue();
    }
    public function __clone()
    {
        $this->values = clone $this->values;
        $this->constraints = clone $this->constraints;
    }
    public function find(string $name): ?NamespaceValue
    {
        for ($scope = $this; $scope !== null; $scope = $scope->parent) {
            if ($scope->values->has($name)) {
                return $scope;
            }
        }
        return null;
    }
    public function globalScope(): NamespaceValue
    {
        $scope = $this;
        while ($scope->parent !== null) {
            $scope = $scope->parent;
        }
        return $scope;
    }
}
class Context
{
    public function __construct(
        public NamespaceValue $scope,
        public mixed $previous = null,
        public ?SpoonError $error = null,
        public bool $inFunction = false,
        public int $loopDepth = 0,
        public ?Document $document = null,
        public ?CompileCache $compiled = null,
    ) {
    }
    public function with(mixed ...$updates): Context
    {
        $copy = clone $this;
        foreach ($updates as $key => $value) {
            if (!is_string($key) || !property_exists($this, $key)) {
                throw new \LogicException('Invalid context field');
            }
            $copy->$key = $value;
        }
        return $copy;
    }
}
class CompileCache
{
    public array $entries = [];
}
class Immediate
{
    public function __construct(public mixed $value)
    {
    }
}
class ReferenceValue
{
    public function __construct(public mixed $owner, public mixed $key, public string $mode, public array $types = [])
    {
    }
}
class ControlSignal extends \Exception
{
    public function __construct(public mixed $value)
    {
        parent::__construct();
    }
}
class ReturnSignal extends ControlSignal
{
}
class BreakSignal extends ControlSignal
{
}
class ContinueSignal extends ControlSignal
{
}
class FunctionValue
{
    public function __construct(public Node $definition, public NamespaceValue $closure, public ?Document $document, public Interpreter $interpreter, public ?CompileCache $compiled = null)
    {
    }
    public function parameters(): array
    {
        return $this->definition->parameters;
    }
}
class PartialFactory
{
    public function __construct(public mixed $target, public array $parameters, public NamespaceValue $closure)
    {
    }
}
class PartialFunction
{
    public function __construct(public mixed $target, public ObjectValue $fixed)
    {
    }
}
class BoundFunction
{
    public function __construct(public mixed $target, public mixed $receiver)
    {
    }
}
interface VmCallable
{
    public function vmCall(Interpreter $vm, array $args, ObjectValue $kwargs, Context $ctx): mixed;
}
class MethodFunction implements VmCallable
{
    public function __construct(public string $typeName, public string $name)
    {
    }
    public function vmCall(Interpreter $vm, array $args, ObjectValue $kwargs, Context $ctx): mixed
    {
        $arguments = bind_method([['self'], ...method_signatures()[$this->typeName][$this->name]], $args, $kwargs);
        $actual = $vm->valueType($arguments[0]);
        while ($actual !== null && $actual !== $vm->types[$this->typeName]) {
            $actual = $actual->base;
        }
        if ($actual === null) {
            fail('TypeError', 'Expected ' . $this->typeName . ' receiver');
        }
        return $vm->builtinMethod($this->typeName, $this->name, $arguments, $ctx);
    }
}
class IteratorValue
{
    private bool $started = false;
    private bool $done = false;
    public function __construct(private \Iterator $iterator, public ?\Closure $factory = null)
    {
    }
    public function nextValue(): mixed
    {
        if ($this->done) {
            fail('StopIteration', 'Iterator exhausted');
        }
        if ($this->started) {
            $this->iterator->next();
        } else {
            $this->started = true;
        }
        if (!$this->iterator->valid()) {
            $this->done = true;
            fail('StopIteration', 'Iterator exhausted');
        }
        return $this->iterator->current();
    }
}
class Omitted
{
}
function omitted(): Omitted
{
    static $value = null;
    return $value ??= new Omitted();
}

function kind(mixed $value): string
{
    if (($value instanceof ArrayValue || $value instanceof ObjectValue || $value instanceof NamespaceValue || $value instanceof Instance) && $value->typeObject !== null) {
        return $value->typeObject->name;
    }
    return match (true) {
        $value === null => 'null', is_bool($value) => 'boolean', is_int($value) || is_float($value) => 'number', is_string($value) => 'string',
        $value instanceof ArrayValue => 'array', $value instanceof ObjectValue => 'object', $value instanceof BinaryValue => 'binary',
        $value instanceof NamespaceValue => 'namespace', $value instanceof TypeValue => 'type', $value instanceof NativeValue => 'native',
        $value instanceof IteratorValue => 'iterator', $value instanceof Stream => 'stream',
        $value instanceof FunctionValue || $value instanceof PartialFactory || $value instanceof PartialFunction || $value instanceof BoundFunction || $value instanceof VmCallable => 'function',
        default => 'unknown',
    };
}
function integer(mixed $value): int
{
    if (!is_int($value) && (!is_float($value) || !is_finite($value) || floor($value) !== $value)) {
        fail('TypeError', 'An integer number is required');
    }
    if (is_float($value) && ($value >= (float)PHP_INT_MAX || $value < (float)PHP_INT_MIN)) {
        fail('OverflowError', 'Integer outside the host range');
    }
    return (int)$value;
}
function truncate_number(mixed $value): int
{
    if (!is_int($value) && !is_float($value)) {
        fail('TypeError', 'Expected number');
    }
    if (is_float($value) && !is_finite($value)) {
        fail('ValueError', 'Cannot truncate nonfinite number');
    }
    return is_int($value) ? $value : integer($value < 0 ? ceil($value) : floor($value));
}

function boolean(mixed $value): bool
{
    if (!is_bool($value)) {
        fail('TypeError', 'A condition must be boolean');
    }
    return $value;
}
function compatible(mixed $left, mixed $right): bool
{
    $first = $left instanceof Instance || $left instanceof ArrayValue || $left instanceof ObjectValue || $left instanceof NamespaceValue ? $left->typeObject : null;
    $second = $right instanceof Instance || $right instanceof ArrayValue || $right instanceof ObjectValue || $right instanceof NamespaceValue ? $right->typeObject : null;
    if ($first !== null && $second !== null) {
        return $first->root() === $second->root();
    }
    if ($first !== null) {
        return $first->root()->base === null && $first->root()->name === kind($right);
    }
    if ($second !== null) {
        return $second->root()->base === null && $second->root()->name === kind($left);
    }
    return kind($left) === kind($right);
}
function equal(mixed $left, mixed $right, array &$active = []): bool
{
    if (!compatible($left, $right)) {
        fail('TypeError', 'Cannot compare different types');
    }
    if ($left instanceof Instance) {
        $left = $left->payload;
    }
    if ($right instanceof Instance) {
        $right = $right->payload;
    }
    if (kind($left) === 'function') {
        return $left === $right;
    }
    if ($left instanceof BinaryValue) {
        return $left->bytes === $right->bytes;
    }
    if (!$left instanceof ArrayValue && !$left instanceof ObjectValue) {
        return kind($left) === 'number' ? $left == $right : $left === $right;
    }
    $pair = spl_object_id($left) . ':' . spl_object_id($right);
    if (isset($active[$pair])) {
        fail('ValueError', 'Cyclic content comparison is unsupported');
    }
    $active[$pair] = true;
    try {
        if (count($left) !== count($right)) {
            return false;
        }
        if ($left instanceof ObjectValue) {
            foreach ($left->keys() as $key) {
                if (!$right->has($key) || !equal($left[$key], $right[$key], $active)) {
                    return false;
                }
            }
        } else {
            foreach ($left->items as $index => $item) {
                if (!equal($item, $right[$index], $active)) {
                    return false;
                }
            }
        }
        return true;
    } finally {
        unset($active[$pair]);
    }
}
function order(mixed $left, mixed $right): int
{
    if (!compatible($left, $right)) {
        fail('TypeError', 'Cannot compare different types');
    }
    if ($left instanceof Instance) {
        $left = $left->payload;
    }
    if ($right instanceof Instance) {
        $right = $right->payload;
    }
    if ($left instanceof ArrayValue) {
        for ($index = 0; $index < min(count($left), count($right)); $index++) {
            if (!equal($left[$index], $right[$index])) {
                return order($left[$index], $right[$index]);
            }
        }
        return count($left) <=> count($right);
    }
    if (!in_array(kind($left), ['number', 'string'], true)) {
        fail('TypeError', 'This type has no ordering');
    }
    if (is_float($left) && is_nan($left) || is_float($right) && is_nan($right)) {
        return 0;
    }
    // strcmp avoids PHP's numeric-string comparison.
    return is_string($left) ? (strcmp($left, $right) <=> 0) : ($left <=> $right);
}
function spaceship(mixed $left, mixed $right): ?int
{
    if (kind($left) !== kind($right) || !in_array(kind($left), ['number', 'string', 'array'], true)) {
        return null;
    }
    if ($left instanceof ArrayValue) {
        for ($index = 0; $index < min(count($left), count($right)); $index++) {
            $value = spaceship($left[$index], $right[$index]);
            if ($value !== 0) {
                return $value;
            }
        }
        return count($left) <=> count($right);
    }
    return is_float($left) && is_nan($left) || is_float($right) && is_nan($right) ? null : order($left, $right);
}
function validate_native_array(array $value): void
{
    foreach (array_keys($value) as $key) {
        if (\ReflectionReference::fromArrayElement($value, $key) !== null) {
            fail('TypeError', 'Native PHP array references require explicit Spoon containers');
        }
    }
}
function literal(mixed $value, ?\SplObjectStorage $memo = null): mixed
{
    $memo ??= new \SplObjectStorage();
    if (is_string($value)) {
        return scalar_text($value);
    }
    if (is_array($value)) {
        validate_native_array($value);
        return new ArrayValue(array_map(static fn (mixed $item): mixed => literal($item, $memo), $value));
    }
    if ($value instanceof \stdClass) {
        if ($memo->offsetExists($value)) {
            return $memo[$value];
        } $copy = new ObjectValue();
        $memo[$value] = $copy;
        foreach ($value as $key => $item) {
            $copy[(string)$key] = literal($item, $memo);
        }
        return $copy;
    }
    if (!$value instanceof ArrayValue && !$value instanceof ObjectValue) {
        return $value;
    }
    if ($memo->offsetExists($value)) {
        return $memo[$value];
    }
    $copy = $value instanceof ArrayValue ? new ArrayValue() : new ObjectValue();
    $memo[$value] = $copy;
    if ($value instanceof ArrayValue) {
        foreach ($value->items as $item) {
            $copy[] = literal($item, $memo);
        }
    } else {
        foreach ($value->keys() as $key) {
            $copy[$key] = literal($value[$key], $memo);
        }
    }
    $copy->constraint = $value->constraint;
    $copy->locked = $value->locked;
    $copy->typeObject = $value->typeObject;
    return $copy;
}
function parameters(mixed $function): ?array
{
    if ($function instanceof FunctionValue) {
        return $function->parameters();
    }
    if ($function instanceof PartialFactory) {
        return $function->parameters;
    }
    if ($function instanceof PartialFunction) {
        return array_values(array_filter(parameters($function->target) ?? [], static fn (Parameter $parameter): bool => !$function->fixed->has($parameter->name)));
    }
    if ($function instanceof BoundFunction) {
        $items = parameters($function->target);
        return $items !== null && $items !== [] && $items[0]->option === null ? array_slice($items, 1) : $items;
    }
    return $function instanceof ExportFunction ? $function->parameters : null;
}
function bind_method(array $specification, array $arguments, ObjectValue $keywords): array
{
    $remaining = clone $keywords;
    $values = [];
    $position = 0;
    foreach ($specification as $parameter) {
        $name = $parameter[0];
        if (str_starts_with($name, '*')) {
            array_push($values, ...array_slice($arguments, $position));
            $position = count($arguments);
            break;
        }
        if ($position < count($arguments)) {
            if ($remaining->has($name)) {
                fail('TypeError', 'Argument supplied twice: ' . $name);
            }
            $value = $arguments[$position++];
        } elseif ($remaining->has($name)) {
            $value = $remaining[$name];
            unset($remaining[$name]);
        } elseif (count($parameter) === 2) {
            $value = $parameter[1];
        } else {
            fail('TypeError', 'Missing argument: ' . $name);
        }
        $values[] = $value;
    }
    if ($position < count($arguments) || count($remaining) !== 0) {
        fail('TypeError', 'Unexpected arguments');
    }
    while ($values !== [] && $values[count($values) - 1] instanceof Omitted) {
        array_pop($values);
    }
    return $values;
}

function method_signatures(): array
{
    static $signatures = null;
    if ($signatures === null) {
        $signatures = [
            'null' => [
                'to_string' => [['*options']],
                'copy' => [],
                'init' => [['*values']],
                'init_type' => [],
                'to_json_code' => [['serialize', true]],
            ],
            'boolean' => [
                'to_string' => [['*options']],
                'copy' => [],
                'init' => [['*values']],
                'init_type' => [],
                'to_json_code' => [['serialize', true]],
                'to_number' => [],
            ],
            'number' => [
                'to_string' => [['fmt', omitted()]],
                'copy' => [],
                'init' => [['*values']],
                'init_type' => [],
                'to_json_code' => [['serialize', true]],
                'round' => [['precision', 0], ['mode', 'half_away_from_zero']],
                'int' => [],
                'abs' => [],
                'to_binary' => [['*options']],
            ],
            'string' => [
                'to_string' => [['*options']],
                'copy' => [],
                'length' => [],
                'is_empty' => [],
                'init' => [['*values']],
                'init_type' => [],
                'to_json_code' => [['serialize', true]],
                'to_iterator' => [],
                'is_reiterable' => [],
                'to_array' => [],
                'to_binary' => [['*options']],
                'to_number' => [['fmt', omitted()]],
                'normalize' => [['form', 'NFC']],
                'encode' => [['encoding', 'unicode_escape']],
                'decode' => [['encoding', 'unicode_escape']],
                'get' => [['index'], ['default', null]],
                'index' => [['sub'], ['position', 0]],
                'index_last' => [['sub'], ['position', null]],
                'find' => [['sub'], ['position', 0]],
                'count' => [['sub']],
                'slice' => [['start', null], ['end', null], ['step', 1]],
                'reverse' => [],
                'repeat' => [['count']],
                'chunk' => [['size'], ['padding', omitted()]],
                'chunk_exact' => [['size']],
                'starts_with' => [['prefix'], ['position', 0]],
                'ends_with' => [['suffix'], ['end_position', null]],
                'trim' => [['chars', null]],
                'trim_start' => [['chars', null]],
                'trim_end' => [['chars', null]],
                'remove_prefix' => [['prefix']],
                'remove_suffix' => [['suffix']],
                'replace' => [['old'], ['new'], ['count', null]],
                'split' => [['separator'], ['maxsplit', null]],
                'split_last' => [['separator'], ['maxsplit', null]],
                'partition' => [['separator']],
                'partition_last' => [['separator']],
                'pad_start' => [['width'], ['fillchar', null]],
                'pad_end' => [['width'], ['fillchar', null]],
                'center' => [['width'], ['fillchar', null]],
                'lower' => [],
                'upper' => [],
            ],
            'binary' => [
                'to_string' => [['encoding', 'byte_escape']],
                'copy' => [],
                'length' => [],
                'is_empty' => [],
                'init' => [['*values']],
                'init_type' => [],
                'to_json_code' => [['serialize', true]],
                'to_iterator' => [],
                'is_reiterable' => [],
                'to_array' => [],
                'to_number' => [['*options']],
                'get' => [['index'], ['default', null]],
                'index' => [['sub'], ['position', 0]],
                'index_last' => [['sub'], ['position', null]],
                'find' => [['sub'], ['position', 0]],
                'count' => [['sub']],
                'slice' => [['start', null], ['end', null], ['step', 1]],
                'reverse' => [],
                'repeat' => [['count']],
                'chunk' => [['size'], ['padding', omitted()]],
                'chunk_exact' => [['size']],
                'starts_with' => [['prefix'], ['position', 0]],
                'ends_with' => [['suffix'], ['end_position', null]],
                'trim' => [['chars', null]],
                'trim_start' => [['chars', null]],
                'trim_end' => [['chars', null]],
                'remove_prefix' => [['prefix']],
                'remove_suffix' => [['suffix']],
                'replace' => [['old'], ['new'], ['count', null]],
                'split' => [['separator'], ['maxsplit', null]],
                'split_last' => [['separator'], ['maxsplit', null]],
                'partition' => [['separator']],
                'partition_last' => [['separator']],
                'pad_start' => [['width'], ['fillchar', null]],
                'pad_end' => [['width'], ['fillchar', null]],
                'center' => [['width'], ['fillchar', null]],
                'lower' => [],
                'upper' => [],
            ],
            'array' => [
                'to_string' => [['*options']],
                'copy' => [],
                'length' => [],
                'is_empty' => [],
                'set_type' => [['*types']],
                'init' => [['*values']],
                'init_type' => [],
                'to_json_code' => [['serialize', true]],
                'to_iterator' => [],
                'is_reiterable' => [],
                'to_object' => [],
                'get' => [['index'], ['default', null]],
                'index' => [['value'], ['position', 0]],
                'index_last' => [['value'], ['position', null]],
                'find' => [['value'], ['position', 0]],
                'count' => [['value']],
                'slice' => [['start', null], ['end', null], ['step', 1]],
                'reverse' => [],
                'repeat' => [['count']],
                'chunk' => [['size'], ['padding', omitted()]],
                'chunk_exact' => [['size']],
                'sort' => [['compare', omitted()]],
                'map' => [['callback']],
                'filter' => [['callback']],
                'each' => [['callback']],
                'join' => [['separator', '']],
                'push' => [['value']],
                'insert' => [['value'], ['index', 0]],
                'remove' => [['index', 0]],
                'extend' => [['other'], ['index', null]],
                'delete' => [['start', null], ['end', null]],
                'pop' => [],
                'clear' => [],
                'sum' => [],
                'min' => [],
                'max' => [],
            ],
            'object' => [
                'to_string' => [['*options']],
                'copy' => [],
                'length' => [],
                'is_empty' => [],
                'set_type' => [['*types']],
                'init' => [['*values']],
                'init_type' => [],
                'to_json_code' => [['serialize', true]],
                'to_iterator' => [],
                'is_reiterable' => [],
                'to_array' => [],
                'get' => [['key'], ['default', null]],
                'has_key' => [['key']],
                'set_default' => [['key'], ['value']],
                'remove' => [['key'], ['default', null]],
                'delete' => [['key']],
                'update' => [['iterable']],
                'keys_equal' => [['other']],
                'is_subset' => [['other']],
                'is_superset' => [['other']],
                'is_disjoint' => [['other']],
                'union' => [['*others']],
                'union_update' => [['*others']],
                'intersection' => [['*others']],
                'intersection_update' => [['*others']],
                'difference' => [['*others']],
                'difference_update' => [['*others']],
                'symmetric_difference' => [['other']],
                'symmetric_difference_update' => [['other']],
                'keys' => [],
                'values' => [],
                'items' => [],
                'clear' => [],
            ],
            'namespace' => [
                'to_string' => [['*options']],
                'copy' => [],
                'length' => [],
                'set_type' => [['*types']],
                'init' => [['*values']],
                'init_type' => [],
                'to_json_code' => [['serialize', true]],
                'to_iterator' => [],
                'is_reiterable' => [],
                'to_array' => [],
                'to_object' => [],
            ],
            'function' => [
                'to_string' => [['*options']],
                'init' => [['*values']],
                'init_type' => [],
                'to_json_code' => [['serialize', true]],
            ],
            'type' => [
                'to_string' => [['*options']],
                'copy' => [],
                'set_type' => [['type_spec']],
                'init' => [['*values']],
                'init_type' => [],
                'to_json_code' => [['serialize', true]],
            ],
            'native' => [
                'to_string' => [['*options']],
                'init' => [['*values']],
                'init_type' => [],
                'to_json_code' => [['serialize', true]],
                'can_convert' => [['*types']],
                'is_array' => [],
                'is_object' => [],
                'is_callable' => [],
                'to_spoon' => [],
                'to_iterator' => [],
            ],
            'iterator' => [
                'to_string' => [['*options']],
                'init' => [['*values']],
                'init_type' => [],
                'to_json_code' => [['serialize', true]],
                'to_iterator' => [],
                'is_reiterable' => [],
                'to_array' => [],
                'to_object' => [],
                'next' => [],
            ],
            'stream' => [
                'to_string' => [['*options']],
                'init' => [['*values']],
                'init_type' => [],
                'to_json_code' => [['serialize', true]],
                'to_iterator' => [],
                'to_array' => [],
                'read' => [['size', -1]],
                'read_line' => [['size', -1]],
                'write' => [['data']],
                'write_all' => [['data']],
                'seek' => [['offset']],
                'truncate' => [['size']],
                'read_all' => [],
                'flush' => [],
                'tell' => [],
                'is_closed' => [],
                'is_readable' => [],
                'is_writable' => [],
                'is_seekable' => [],
            ],
        ];
    }
    return $signatures;
}

trait Evaluation
{
    public function exec(string $source, string $label = '<source>'): mixed
    {
        $document = (new Reader($source, $label))->read();
        $this->context->document = $document;
        $this->context->scope->document = $document;
        if (!str_starts_with($label, '<')) {
            $this->context->scope->location = $this->host->absoluteSource($label);
        }
        return $this->jsonEvaluate($document->value, $this->context);
    }
    public function exec_code(string $source, string $label = '<source>'): mixed
    {
        $document = (new Reader($source, $label))->read();
        return $this->evaluate($document->value, $this->context->with(document: $document));
    }
    public function command(string $source, string $label = '<command>'): mixed
    {
        return $this->context->previous = $this->exec_code($source, $label);
    }
    public function eval(mixed $value, ?Context $ctx = null): mixed
    {
        return $this->evaluate($value, $ctx ?? $this->context);
    }
    public function run(mixed ...$code): mixed
    {
        return $this->sequence(new ArrayValue($code), $this->context);
    }
    public function drain(): null
    {
        return $this->host->drain();
    }
    public function jsonEvaluate(mixed $value, Context $ctx): mixed
    {
        if ($value instanceof ArrayValue) {
            if (token_in($value->items[0] ?? null, ['spoon', ':'])) {
                return $this->evaluate($value, $ctx);
            }
            return new ArrayValue(array_map(fn (mixed $item): mixed => $this->jsonEvaluate($item, $ctx), $value->items));
        }
        if ($value instanceof ObjectValue) {
            $result = new ObjectValue();
            foreach ($value->keys() as $key) {
                $result[$key] = $this->jsonEvaluate($value[$key], $ctx);
            }
            return $result;
        }
        return $value;
    }
    public function evaluate(mixed $value, Context $ctx): mixed
    {
        try {
            if ($value instanceof Immediate) {
                return $value->value;
            }
            if (is_array($value) || $value instanceof \stdClass) {
                $value = literal($value);
            }
            if ($value instanceof ArrayValue) {
                if (is_string($value->items[0] ?? null)) {
                    return $this->commandValue($value, $ctx);
                }
                return new ArrayValue(array_map(fn (mixed $item): mixed => $this->evaluate($item, $ctx), $value->items));
            }
            if ($value instanceof ObjectValue) {
                $result = new ObjectValue();
                foreach ($value->keys() as $key) {
                    $result[scalar_text($key)] = $this->evaluate($value[$key], $ctx);
                }
                return $result;
            }
            return is_string($value) ? scalar_text($value) : $value;
        } catch (SpoonError $error) {
            if (is_object($value) && $ctx->document?->spans->offsetExists($value)) {
                $error->locations[] = $ctx->document->report(...$ctx->document->spans[$value]);
            }
            throw $error;
        } catch (ParseError|JSON5DecodeError $error) {
            fail('SyntaxError', $error->getMessage());
        } catch (\TypeError $error) {
            fail('TypeError', $error->getMessage());
        } catch (\ValueError $error) {
            fail('ValueError', $error->getMessage());
        } catch (\DivisionByZeroError $error) {
            fail('ZeroDivisionError', $error->getMessage());
        } catch (\ArithmeticError $error) {
            fail('ValueError', $error->getMessage());
        }
    }
    public function sequence(mixed $code, Context $ctx): mixed
    {
        if (!$code instanceof ArrayValue) {
            fail('TypeError', 'Expected code array');
        }
        foreach ($code->items as $statement) {
            $ctx->previous = $this->evaluate($statement, $ctx);
        }
        return $ctx->previous;
    }
    public function atom(mixed $value, Context $ctx): mixed
    {
        if ($value instanceof Immediate) {
            return $value->value;
        }
        if ($value instanceof ReferenceValue) {
            return $this->read($value, $ctx);
        }
        return $value instanceof Node ? $this->node($value, $ctx) : $this->evaluate($value, $ctx);
    }
    public function commandValue(ArrayValue $command, Context $ctx): mixed
    {
        if (count($command) === 0) {
            return new ArrayValue();
        }
        $head = scalar_text($command[0]);
        $arguments = array_slice($command->items, 1);
        if (isset($this->syntax[$head]) && $head !== ':' && $head !== '::') {
            return $this->syntaxCall($head, $arguments, $ctx);
        }
        $exported = $ctx->scope->find($head)?->values->get($head);
        if ($exported instanceof ExportFunction && $exported->syntax) {
            return $exported->vmCall($this, $arguments, new ObjectValue(), $ctx);
        }
        $key = spl_object_id($command) . ':' . serialize($this->types->keys());
        $cached = $ctx->compiled?->entries[$key] ?? null;
        if ($cached !== null && $cached[0] === $command) {
            $tree = $cached[1];
        } else {
            $tree = (new Parser($command, $this->types->keys()))->command();
            if ($ctx->compiled !== null) {
                $ctx->compiled->entries[$key] = [$command, $tree];
            }
        }
        return $this->node($tree, $ctx);
    }
    public function expression(array $arguments, Context $ctx): mixed
    {
        if ($arguments === []) {
            fail('SyntaxError', 'Expected an expression');
        }
        $parser = new Parser($arguments, $this->types->keys());
        $tree = $parser->expression(seed: ast('previous'));
        $parser->finish();
        return $this->node($tree, $ctx);
    }
    public function node(Node $tree, Context $ctx, mixed $leftValue = null): mixed
    {
        try {
            return $this->evaluateNode($tree, $ctx, $leftValue);
        } catch (ParseError $error) {
            fail('SyntaxError', $error->getMessage());
        } catch (\TypeError $error) {
            fail('TypeError', $error->getMessage());
        } catch (\ValueError $error) {
            fail('ValueError', $error->getMessage());
        } catch (\DivisionByZeroError $error) {
            fail('ZeroDivisionError', $error->getMessage());
        } catch (\ArithmeticError $error) {
            fail('ValueError', $error->getMessage());
        }
    }
    private function evaluateNode(Node $tree, Context $ctx, mixed $leftValue): mixed
    {
        switch ($tree->kind) {
            case 'value': return $tree->quoted ? literal($tree->source) : $this->evaluate($tree->source, $ctx);
            case 'previous': return $ctx->previous;
            case 'left_value': return $leftValue;
            case 'path': return $this->atom($this->reference($tree, $ctx), $ctx);
            case 'assignment':
                $target = $this->reference($tree->target, $ctx, true);
                $initial = $tree->reuse ? $this->read($target, $ctx) : null;
                return $this->write($target, $this->node($tree->value, $ctx, $initial), $ctx);
            case 'right_assignment':
                $value = $this->node($tree->value, $ctx, $leftValue);
                return $this->write($this->reference($tree->target, $ctx, true), $value, $ctx);
            case 'expansion':
                $value = $this->node($tree->value, $ctx, $leftValue);
                $this->expand($tree->parameters, $value, $ctx);
                return $value;
            case 'unary': return $this->operation($tree->operator, [$this->node($tree->operand, $ctx, $leftValue)], $ctx);
            case 'syntax_call':
                $exported = $ctx->scope->find($tree->name)?->values->get($tree->name);
                if (!isset($this->syntax[$tree->name]) && !($exported instanceof ExportFunction && $exported->syntax)) {
                    fail('NameError', 'Unknown syntax function: ' . $tree->name);
                }
                $value = $this->node($tree->operand, $ctx, $leftValue);
                $argument = token_in($tree->name, ['exec', 'eval', 'run']) ? $value : new Immediate($value);
                return $this->commandValue(new ArrayValue([$tree->name, $argument]), $ctx);
            case 'binary':
                $left = $this->node($tree->left, $ctx, $leftValue);
                if ($tree->operator === '&&') {
                    return boolean($left) && boolean($this->node($tree->right, $ctx, $leftValue));
                }
                if ($tree->operator === '||') {
                    return boolean($left) || boolean($this->node($tree->right, $ctx, $leftValue));
                }
                return $this->operation($tree->operator, [$left, $this->node($tree->right, $ctx, $leftValue)], $ctx);
            case 'comparison':
                $left = $this->node($tree->operands[0], $ctx, $leftValue);
                foreach ($tree->operators as $index => $operator) {
                    $right = $this->node($tree->operands[$index + 1], $ctx, $leftValue);
                    if (!boolean($this->operation($operator, [$left, $right], $ctx))) {
                        return false;
                    }
                    $left = $right;
                }
                return true;
            case 'choice': return $this->node(boolean($this->node($tree->condition, $ctx, $leftValue)) ? $tree->yes : $tree->no, $ctx, $leftValue);
            case 'definition':
                foreach ($tree->return_types as $spec) {
                    if ($spec->head === 'auto') {
                        fail('TypeError', 'Return type inference is not allowed');
                    }
                }
                $parameters = [];
                foreach ($tree->parameters as $parameter) {
                    $copy = clone $parameter;
                    if ($copy->hasDefault) {
                        $copy->default = new Immediate($this->evaluate($parameter->default, $ctx));
                    }
                    $parameters[] = $copy;
                }
                $definition = new Node('definition', array_replace($tree->fields, ['parameters' => $parameters]));
                $function = new FunctionValue($definition, $ctx->scope, $ctx->document, $this);
                return $this->compile_default ? $this->compileFunction($function) : $function;
            case 'call':
                $function = $this->node($tree->receiver, $ctx, $leftValue);
                if (!$this->isCallable($function)) {
                    fail('TypeError', 'Expected a callable value');
                }
                if ($tree->direct) {
                    $raw = $tree->arguments[0];
                    if ($raw instanceof ObjectValue) {
                        $args = [];
                        $kwargs = new ObjectValue();
                        foreach ($raw->keys() as $key) {
                            $kwargs[$key] = $this->evaluate($raw[$key], $ctx);
                        }
                    } else {
                        $args = array_map(fn (mixed $value): mixed => $this->evaluate($value, $ctx), $raw->items);
                        $kwargs = new ObjectValue();
                    }
                } elseif ($tree->apply) {
                    [$args, $kwargs] = $this->applyArguments($tree->arguments, $ctx);
                } else {
                    $args = array_map(fn (mixed $value): mixed => $this->evaluate($value, $ctx), $tree->arguments);
                    $kwargs = new ObjectValue();
                }
                return $this->call($function, $args, $kwargs, $ctx);
            case 'receiver_call':
                $receiver = $this->node($tree->receiver, $ctx, $leftValue);
                $function = $tree->target instanceof ArrayValue ? $this->evaluate($tree->target, $ctx) : $this->read(new ReferenceValue($receiver, $tree->target, '.'), $ctx);
                if (!$this->isCallable($function)) {
                    fail('TypeError', 'Expected a callable value');
                }
                if ($tree->apply) {
                    [$args, $kwargs] = $this->applyArguments($tree->arguments, $ctx);
                } else {
                    $args = array_map(fn (mixed $value): mixed => $this->evaluate($value, $ctx), $tree->arguments);
                    $kwargs = new ObjectValue();
                }
                return $this->call($function, $tree->target instanceof ArrayValue ? [$receiver, ...$args] : $args, $kwargs, $ctx);
            case 'type_check':
                $value = $this->node($tree->value, $ctx, $leftValue);
                $targets = $this->typeValues($this->node($tree->types, $ctx, $leftValue), $ctx);
                for ($type = $this->valueType($value); $type !== null; $type = $type->base) {
                    if (in_array($type, $targets, true)) {
                        return true;
                    }
                    if ($type->builtin) {
                        break;
                    }
                }
                return false;
            case 'branches':
                foreach ($tree->branches as [$condition, $code]) {
                    if (boolean($this->node($condition, $ctx, $leftValue))) {
                        return $this->sequence($code, $ctx->with());
                    }
                }
                return null;
            case 'loop': return $this->loopValues($this->node($tree->source, $ctx, $leftValue), $tree->mode, $tree->target, $tree->code, $ctx, $tree->operator);
            default: throw new \LogicException('Unknown AST node: ' . $tree->kind);
        }
    }
}

trait References
{
    public function valueType(mixed $value): ?TypeValue
    {
        if (($value instanceof ArrayValue || $value instanceof ObjectValue || $value instanceof NamespaceValue || $value instanceof Instance) && $value->typeObject !== null) {
            return $value->typeObject;
        }
        return $this->types->get(kind($value));
    }
    public function nativeValue(mixed $value): ?NativeValue
    {
        return $value instanceof NativeValue ? $value : ($value instanceof Instance && $value->payload instanceof NativeValue ? $value->payload : null);
    }
    public function reference(Node $path, Context $ctx, bool $assignment = false): ReferenceValue|Immediate
    {
        if ($path->types !== [] && !$assignment) {
            fail('SyntaxError', 'Type annotations require an assignment target');
        }
        $root = $path->root;
        $steps = $path->steps;
        if ($root->kind === 'name') {
            $name = $root->value;
            if (!is_string($name)) {
                fail('TypeError', 'Variable name must be string');
            }
            if (token_in($name, ['local', 'outer', 'global'])) {
                if ($steps === []) {
                    if ($assignment) {
                        fail('SyntaxError', 'A namespace cannot be assigned');
                    }
                    return new Immediate($name === 'local' ? $ctx->scope : ($name === 'global' ? $ctx->scope->globalScope() : $ctx->scope->parent));
                }
                [$mode, $raw] = array_shift($steps);
                $key = $this->evaluate($raw, $ctx);
                if (!is_string($key)) {
                    fail('TypeError', 'Variable names must be strings');
                }
                $scope = $name === 'local' ? $ctx->scope : ($name === 'global' ? $ctx->scope->globalScope() : $ctx->scope->parent?->find($key));
                if ($scope === null) {
                    fail('NameError', 'Undefined outer variable: ' . $key);
                }
                $current = new ReferenceValue($scope, $key, 'variable');
            } elseif (token_in($name, ['<>', '<!>', '<!!>'])) {
                $value = $name === '<>' ? $ctx->previous : ($ctx->error === null ? null : ($name === '<!>' ? $ctx->error->name : $ctx->error->value()));
                $current = new Immediate($value);
            } elseif ($name === 'native_global') {
                $current = new Immediate(new NativeValue($this->host->nativeGlobal()));
            } else {
                $current = new ReferenceValue($assignment && $steps === [] ? $ctx->scope : ($ctx->scope->find($name) ?? $ctx->scope), $name, 'variable');
            }
        } else {
            $current = new Immediate($this->node($root, $ctx));
        }
        foreach ($steps as [$mode, $raw]) {
            $current = new ReferenceValue($this->atom($current, $ctx), $this->evaluate($raw, $ctx), $mode);
        }
        if ($current instanceof ReferenceValue) {
            $current->types = $path->types;
        } elseif ($path->types !== [] || $assignment) {
            fail('SyntaxError', 'Expected an assignment target');
        }
        return $current;
    }
    public function read(ReferenceValue $reference, Context $ctx): mixed
    {
        if ($reference->mode === 'variable') {
            $scope = $reference->owner->find($reference->key);
            if ($scope !== null) {
                return $scope->values[$reference->key];
            }
            if ($this->host->moduleNames->has($reference->key)) {
                return $this->host->moduleNames[$reference->key];
            }
            fail('NameError', 'Undefined variable: ' . $reference->key);
        }
        $result = $this->member($reference->owner, $reference->key, $reference->mode, $ctx);
        $native = $this->nativeValue($reference->owner);
        $bind = token_in($reference->mode, ['.', '..']) && ($native === null || $reference->key === 'to_json_code') || $reference->mode === '...' && $native !== null;
        if ($bind && $this->isCallable($result) && !$result instanceof NativeValue && !$result instanceof TypeValue && !$this->firstArgumentFixed($result)) {
            return new BoundFunction($result, $reference->owner);
        }
        return $result;
    }
    private function firstArgumentFixed(mixed $function): bool
    {
        $fixed = new ObjectValue();
        while ($function instanceof BoundFunction || $function instanceof PartialFunction || $function instanceof PartialFactory) {
            if ($function instanceof BoundFunction) {
                return true;
            }
            if ($function instanceof PartialFunction) {
                foreach ($function->fixed->keys() as $key) {
                    $fixed[$key] = true;
                }
            }
            $function = $function->target;
        }
        $parameters = parameters($function);
        return $parameters !== null && $parameters !== [] && $fixed->has($parameters[0]->name);
    }
    public function write(ReferenceValue $reference, mixed $value, Context $ctx): mixed
    {
        $owner = $reference->owner;
        $key = $reference->key;
        $mode = $reference->mode;
        if ($mode === '.' && token_in($key, ['type_name', 'base_type', 'root_type'])) {
            fail('TypeError', 'Type information is read-only');
        }
        $native = $this->nativeValue($owner);
        if ($native !== null) {
            if ($mode !== '...') {
                return $this->nativeWrite($native, $key, $mode, $value);
            }
            $type = $owner instanceof Instance ? $owner->typeObject : null;
            if ($type === null || $type->base === null || $type->locked) {
                fail('TypeError', 'Type members are read-only');
            }
            $type->members[$key] = $value;
            return $value;
        }
        $type = $owner instanceof ArrayValue || $owner instanceof ObjectValue || $owner instanceof NamespaceValue || $owner instanceof Instance ? $owner->typeObject : null;
        if ($mode !== '.' && $mode !== '...' && $type?->members->has('set_item')) {
            $this->call($type->members['set_item'], [$owner, $key, $value], new ObjectValue(), $ctx);
            return $value;
        }
        if ($owner instanceof NamespaceValue && $mode !== '.') {
            if (!is_string($key)) {
                fail('TypeError', 'Variable names must be strings');
            }
            $existing = $owner->values->get($key);
            if ($existing instanceof TypeValue && $owner === $owner->globalScope() && $existing->name === $key && $existing !== $value) {
                fail('TypeError', 'Official type names are read-only');
            }
            if ($owner->locked) {
                fail('TypeError', 'Namespace is const');
            }
            $old = $owner->constraints->get($key, []);
            foreach ($old as $spec) {
                if ($spec->head === 'const' && $owner->values->has($key)) {
                    fail('TypeError', 'Cannot assign const');
                }
            }
            [$resolved, $changes] = $this->prepareTypes($reference->types !== [] ? $reference->types : $old, $value, $ctx);
            $constraint = array_map(static fn (TypeSpec $spec): TypeSpec => new TypeSpec($spec->head), $resolved);
            if ($reference->types !== [] && $owner->values->has($key) && !$this->sameSpecs($old, $constraint)) {
                fail('TypeError', 'Cannot change an existing constraint');
            }
            $this->commitConstraints($changes);
            $owner->constraints[$key] = $constraint;
            $owner->values[$key] = $value;
        } elseif ($owner instanceof TypeValue) {
            if (token_in($key, ['type_name', 'base_type', 'root_type']) || $owner->builtin || $owner->locked) {
                fail('TypeError', 'Type members are read-only');
            }
            $owner->members[$key] = $value;
        } elseif ($owner instanceof Instance && $mode !== '.') {
            return $this->write(new ReferenceValue($owner->payload, $key, '...', $reference->types), $value, $ctx);
        } else {
            if ($reference->types !== []) {
                fail('TypeError', 'Element type declarations require a constrained container');
            }
            if ($mode === '.') {
                if ($type === null || $type->base === null || $type->locked) {
                    fail('TypeError', 'Type members are read-only');
                }
                $type->members[$key] = $value;
            } elseif ($owner instanceof ArrayValue) {
                $this->validateWrite($owner, $value);
                $owner[$this->index($owner, $key)] = $value;
            } elseif ($owner instanceof ObjectValue) {
                $this->validateWrite($owner, $value);
                if (!is_string($key)) {
                    fail('TypeError', 'Object keys must be strings');
                }
                $owner[$key] = $value;
            } else {
                fail('TypeError', 'Value does not support element assignment');
            }
        }
        return $value;
    }
    public function index(mixed $value, mixed $key): int
    {
        $index = integer($key);
        $length = $value instanceof ArrayValue ? count($value) : ($value instanceof BinaryValue ? strlen($value->bytes) : mb_strlen($value, 'UTF-8'));
        if ($index < -$length || $index >= $length) {
            fail('IndexError', 'Index out of range');
        }
        return $index < 0 ? $index + $length : $index;
    }
    public function member(mixed $value, mixed $key, string $mode = '', ?Context $ctx = null): mixed
    {
        $ctx ??= $this->context;
        if (token_in($key, ['type_name', 'base_type', 'root_type']) && ($value instanceof TypeValue || $mode === '.')) {
            $type = $value instanceof TypeValue ? $value : $this->valueType($value);
            if ($type === null) {
                fail('TypeError', 'Value has no Spoon type');
            }
            return $key === 'type_name' ? $type->name : ($key === 'base_type' ? $type->base : $type->root());
        }
        if ($value instanceof TypeValue && $mode !== '.' && is_string($key) && $value->members->has($key)) {
            return $value->members[$key];
        }
        $type = $value instanceof ArrayValue || $value instanceof ObjectValue || $value instanceof NamespaceValue || $value instanceof Instance ? $value->typeObject : null;
        $native = $this->nativeValue($value);
        if ($type !== null && ($mode === '.' || $mode === '...' && $native !== null)) {
            if (!is_string($key) || !$type->members->has($key)) {
                fail('KeyError', 'No type member');
            }
            return $type->members[$key];
        }
        if ($native !== null) {
            return $this->nativeMember($native, $key, $mode, $ctx);
        }
        if (($mode === '' || $mode === '..') && $type?->members->has('get_item')) {
            return $this->call($type->members['get_item'], [$value, $key], new ObjectValue(), $ctx);
        }
        if ($value instanceof Instance) {
            return $this->member($value->payload, $key, $mode === '.' ? '.' : '...', $ctx);
        }
        if ($mode !== '.') {
            if ($value instanceof ObjectValue) {
                if (!is_string($key)) {
                    fail('TypeError', 'Object keys must be strings');
                }
                if ($value->has($key)) {
                    return $value[$key];
                }
            } elseif ($value instanceof ArrayValue || $value instanceof BinaryValue || is_string($value)) {
                if (kind($key) !== 'number') {
                    fail('TypeError', 'Sequence indices must be integer numbers');
                }
                $index = $this->index($value, $key);
                return $value instanceof ArrayValue ? $value[$index] : ($value instanceof BinaryValue ? new BinaryValue($value->bytes[$index]) : mb_substr($value, $index, 1, 'UTF-8'));
            } elseif ($value instanceof NamespaceValue) {
                if (!is_string($key)) {
                    fail('TypeError', 'Namespace keys must be strings');
                }
                $scope = $value->find($key);
                if ($scope !== null) {
                    return $scope->values[$key];
                }
            } elseif (!$value instanceof TypeValue) {
                fail('TypeError', 'Value is not an indexable container');
            }
            fail('KeyError', 'No member: ' . (is_string($key) ? $key : kind($key)));
        }
        $actual = $this->valueType($value);
        if (is_string($key) && $actual?->members->has($key)) {
            return $actual->members[$key];
        }
        fail('KeyError', 'No member: ' . (is_string($key) ? $key : kind($key)));
    }
    public function exists(mixed $value, mixed $key, string $mode, Context $ctx): bool
    {
        try {
            $this->member($value, $key, $mode, $ctx);
            return true;
        } catch (SpoonError $error) {
            if (in_array($error->name, ['KeyError', 'IndexError'], true)) {
                return false;
            }
            throw $error;
        }
    }
    public function protocolMember(mixed $value, string $key, Context $ctx): mixed
    {
        if ($this->nativeValue($value) !== null) {
            return $this->member($value, $key, '...', $ctx);
        }
        if ($value instanceof ObjectValue && $value->has($key)) {
            return $value[$key];
        }
        if ($value instanceof NamespaceValue && ($scope = $value->find($key)) !== null) {
            return $scope->values[$key];
        }
        return $this->member($value, $key, '.', $ctx);
    }
    public function iterate(mixed $value, Context $ctx): \Generator
    {
        $iterator = $this->call($this->protocolMember($value, 'to_iterator', $ctx), [$value], new ObjectValue(), $ctx);
        while (true) {
            try {
                $item = $this->call($this->member($iterator, 'next', '.', $ctx), [$iterator], new ObjectValue(), $ctx);
            } catch (SpoonError $error) {
                if ($error->name === 'StopIteration') {
                    return;
                }
                throw $error;
            }
            yield $item;
        }
    }
    public function isReiterable(mixed $value, Context $ctx): bool
    {
        try {
            $method = $this->protocolMember($value, 'is_reiterable', $ctx);
        } catch (SpoonError $error) {
            if ($error->name === 'KeyError') {
                return false;
            }
            throw $error;
        }
        return boolean($this->call($method, [$value], new ObjectValue(), $ctx));
    }
}

trait TypeConstraints
{
    public function resolveType(mixed $value, Context $ctx, array $allowed = []): TypeValue|string
    {
        if ($value instanceof TypeValue) {
            return $value;
        }
        if (is_string($value)) {
            if (in_array($value, ['any', 'auto', 'const', 'frozen', 'async_function'], true)) {
                if (!in_array($value, $allowed, true)) {
                    fail('TypeError', 'Invalid type keyword: ' . $value);
                }
                return $value;
            }
            $owner = $ctx->scope->find($value);
            $target = $owner !== null ? $owner->values[$value] : $this->types->get($value);
            if ($target instanceof TypeValue) {
                return $target;
            }
        }
        fail('TypeError', 'Expected a type name or type instance');
    }
    public function typeValues(mixed $value, Context $ctx, array $allowed = []): array
    {
        $values = $value instanceof ArrayValue ? $value->items : [$value];
        if ($values === []) {
            fail('TypeError', 'Empty type list');
        }
        $result = [];
        foreach ($values as $item) {
            $type = $this->resolveType($item, $ctx, $allowed);
            if (!in_array($type, $result, true)) {
                $result[] = $type;
            }
        }
        return $result;
    }
    public function resolveSpecs(array $specs, Context $ctx, array $allowed = ['any', 'auto', 'const', 'frozen'], bool $aliases = true, ?\SplObjectStorage $memo = null): array
    {
        $memo ??= new \SplObjectStorage();
        $result = [];
        foreach ($specs as $spec) {
            if ($memo->offsetExists($spec)) {
                array_push($result, ...$memo[$spec]);
                continue;
            }
            $raw = $spec->head instanceof ArrayValue ? $this->evaluate($spec->head, $ctx) : $spec->head;
            if ($raw instanceof ArrayValue) {
                if (!$aliases) {
                    fail('TypeError', 'Type aliases are not allowed here');
                }
                if ($spec->children !== []) {
                    fail('SyntaxError', 'Content types cannot follow a type alias');
                }
                $parser = new Parser($raw, $this->types->keys());
                $expanded = $parser->types();
                $parser->finish();
                if ($expanded === []) {
                    fail('SyntaxError', 'Empty type alias');
                }
                $resolved = $this->resolveSpecs($expanded, $ctx, $allowed, false, $memo);
            } else {
                $resolved = [new TypeSpec($this->resolveType($raw, $ctx, $allowed), $this->resolveSpecs($spec->children, $ctx, aliases: false, memo: $memo))];
            }
            $memo[$spec] = $resolved;
            array_push($result, ...$resolved);
        }
        return $result;
    }
    public function prepareTypes(array $specs, mixed $value, Context $ctx): array
    {
        return $this->prepareResolved($this->resolveSpecs($specs, $ctx), $value, $ctx);
    }
    public function prepareResolved(array $specs, mixed $value, Context $ctx): array
    {
        $actual = $this->valueType($value);
        $resolved = array_map(static fn (TypeSpec $spec): TypeSpec => new TypeSpec($spec->head === 'auto' ? $actual : $spec->head, $spec->children), $specs);
        $changes = [];
        if ($resolved === []) {
            return [$resolved, $changes];
        }
        $choices = array_values(array_filter($resolved, static fn (TypeSpec $spec): bool => $spec->head !== 'const' && $spec->head !== 'frozen'));
        if ($choices !== [] && !array_any($choices, static fn (TypeSpec $spec): bool => $spec->head === 'any' || $spec->head === $actual)) {
            fail('TypeError', 'Type mismatch');
        }
        $locked = array_any($resolved, static fn (TypeSpec $spec): bool => $spec->head === 'frozen');
        if ($locked && !$value instanceof ArrayValue && !$value instanceof ObjectValue) {
            fail('TypeError', 'frozen requires a container');
        }
        $content = false;
        foreach ($choices as $spec) {
            if ($spec->children === [] || $spec->head !== 'any' && $spec->head !== $actual) {
                continue;
            }
            if (!$value instanceof ArrayValue && !$value instanceof ObjectValue) {
                fail('TypeError', 'Content constraints require array or object');
            }
            $content = true;
            $values = $value instanceof ArrayValue ? $value->items : $value->values();
            $children = [];
            foreach ($spec->children as $child) {
                if ($child->head === 'const') {
                    fail('TypeError', 'const is a variable constraint');
                }
                if ($child->head === 'auto') {
                    $types = [];
                    foreach ($values as $item) {
                        $type = $this->valueType($item);
                        if (!in_array($type, $types, true)) {
                            $types[] = $type;
                            $children[] = new TypeSpec($type, $child->children);
                        }
                    }
                } else {
                    $children[] = $child;
                }
            }
            if ($children === []) {
                fail('TypeError', 'Cannot infer types from an empty container');
            }
            $names = [];
            foreach ($children as $child) {
                if ($child->head !== 'frozen' && !in_array($child->head, $names, true)) {
                    $names[] = $child->head;
                }
            }
            $checks = array_values(array_filter($children, static fn (TypeSpec $child): bool => $child->head !== 'frozen'));
            foreach ($values as $item) {
                array_push($changes, ...$this->prepareResolved($checks, $item, $ctx)[1]);
            }
            $constraint = $names === [] ? $value->constraint : (in_array('any', $names, true) ? null : $names);
            if ($value->constraint !== null && $value->constraint !== $constraint) {
                fail('TypeError', 'Cannot change existing content constraints');
            }
            $changes[] = [$value, $constraint, $value->locked || $locked || array_any($children, static fn (TypeSpec $child): bool => $child->head === 'frozen')];
        }
        if ($locked && !$content) {
            $changes[] = [$value, $value->constraint, true];
        }
        return [$resolved, $changes];
    }
    public function commitConstraints(array $changes): void
    {
        $seen = [];
        foreach ($changes as [$container, $names, $locked]) {
            $id = spl_object_id($container);
            if (isset($seen[$id]) && $seen[$id] !== [$names, $locked]) {
                fail('TypeError', 'Conflicting constraints on a shared container');
            }
            $seen[$id] = [$names, $locked];
        }
        foreach ($changes as [$container, $names, $locked]) {
            $container->constraint = $names;
            $container->locked = $locked;
        }
    }
    public function checkTypes(array $specs, mixed $value, Context $ctx): void
    {
        $this->commitConstraints($this->prepareResolved($this->resolveSpecs($specs, $ctx, ['any', 'const', 'frozen']), $value, $ctx)[1]);
    }
    public function validateWrite(ArrayValue|ObjectValue $container, mixed $value): void
    {
        if ($container->locked) {
            fail('TypeError', 'Container is frozen');
        }
        $this->validateContent($container, $value);
    }
    public function validateContent(ArrayValue|ObjectValue $container, mixed $value): void
    {
        $names = $container->constraint;
        if ($names === null || in_array('any', $names, true) || array_any($names, fn (mixed $type): bool => is_string($type) ? kind($value) === $type : $this->valueType($value) === $type)) {
            return;
        }
        fail('TypeError', 'Container content type mismatch');
    }
    public function sameSpecs(array $first, array $second): bool
    {
        if (count($first) !== count($second)) {
            return false;
        }
        foreach ($first as $index => $spec) {
            if ($spec->head !== $second[$index]->head || !$this->sameSpecs($spec->children, $second[$index]->children)) {
                return false;
            }
        }
        return true;
    }
    public function describeTypeSpec(TypeSpec $spec): string
    {
        $head = is_string($spec->head) ? $spec->head : ($spec->head instanceof TypeValue ? $spec->head->name : '<type>');
        return ':' . $head . ($spec->children !== [] ? ' [' . implode(' | ', array_map(fn (TypeSpec $child): string => $this->describeTypeSpec($child), $spec->children)) . ']' : '');
    }
    public function functionTypeError(string $subject, array $specs, mixed $value, SpoonError $error): never
    {
        if ($error->name !== 'TypeError') {
            throw $error;
        }
        fail('TypeError', $subject . ': expected ' . implode(' | ', array_map(fn (TypeSpec $spec): string => $this->describeTypeSpec($spec), $specs)) . ', got :' . kind($value));
    }
    public function argumentValues(array $parameters, array $args, ObjectValue $kwargs, Context $ctx): ObjectValue
    {
        $remaining = clone $kwargs;
        $position = 0;
        $values = new ObjectValue();
        foreach ($parameters as $parameter) {
            $name = $parameter->name;
            if ($parameter->option === '*') {
                $value = new ArrayValue(array_slice($args, $position));
                $position = count($args);
            } elseif ($parameter->option === '**') {
                $value = $remaining;
                $remaining = new ObjectValue();
            } elseif ($position < count($args)) {
                if ($remaining->has($name)) {
                    fail('TypeError', 'Argument supplied twice: ' . $name);
                }
                $value = $args[$position++];
            } elseif ($remaining->has($name)) {
                $value = $remaining[$name];
                unset($remaining[$name]);
            } elseif ($parameter->hasDefault) {
                $value = $this->evaluate($parameter->default, $ctx);
            } else {
                fail('TypeError', 'Missing argument: ' . $name);
            }
            $values[$name] = $value;
        }
        if ($position < count($args) || count($remaining) !== 0) {
            fail('TypeError', 'Unexpected arguments');
        }
        return $values;
    }
    public function bindValues(array $parameters, ObjectValue $values, Context $ctx, ?ObjectValue $extraTypes = null): void
    {
        if ($ctx->scope->locked) {
            fail('TypeError', 'Namespace is const');
        }
        $assignments = [];
        $changes = [];
        foreach ($parameters as $parameter) {
            $old = $ctx->scope->constraints->get($parameter->name, []);
            $exists = $ctx->scope->values->has($parameter->name);
            if ($exists && array_any($old, static fn (TypeSpec $spec): bool => $spec->head === 'const')) {
                fail('TypeError', 'Cannot assign const');
            }
            $declarations = $parameter->types !== [] ? $parameter->types : $old;
            try {
                [$specs, $pending] = $this->prepareTypes($declarations, $values[$parameter->name], $ctx);
                $constraint = array_map(static fn (TypeSpec $spec): TypeSpec => new TypeSpec($spec->head), $specs);
                if ($parameter->types !== [] && $exists && !$this->sameSpecs($old, $constraint)) {
                    fail('TypeError', 'Cannot change an existing constraint');
                }
            } catch (SpoonError $error) {
                $this->functionTypeError("Argument '" . $parameter->name . "'", $declarations, $values[$parameter->name], $error);
            }
            $assignments[] = [$parameter->name, $constraint, $values[$parameter->name]];
            array_push($changes, ...$pending);
            $extra = $extraTypes?->get($parameter->name, []);
            if ($extra !== null && $extra !== []) {
                try {
                    array_push($changes, ...$this->prepareTypes($extra, $values[$parameter->name], $ctx)[1]);
                } catch (SpoonError $error) {
                    $this->functionTypeError("Argument '" . $parameter->name . "'", $extra, $values[$parameter->name], $error);
                }
            }
        }
        $this->commitConstraints($changes);
        foreach ($assignments as [$name, $specs, $value]) {
            $ctx->scope->constraints[$name] = $specs;
            $ctx->scope->values[$name] = $value;
        }
    }
    public function bindArguments(array $parameters, array $args, ObjectValue $kwargs, Context $ctx, ?ObjectValue $extraTypes = null): ObjectValue
    {
        $values = $this->argumentValues($parameters, $args, $kwargs, $ctx);
        $this->bindValues($parameters, $values, $ctx, $extraTypes);
        return $values;
    }
    public function expand(array $parameters, mixed $value, Context $ctx): void
    {
        if ($value instanceof ArrayValue) {
            $args = $value->items;
            $kwargs = new ObjectValue();
        } elseif ($value instanceof ObjectValue) {
            $args = [];
            $kwargs = clone $value;
        } else {
            fail('TypeError', 'Expansion requires array or object');
        }
        $this->bindValues($parameters, $this->argumentValues($parameters, $args, $kwargs, $ctx), $ctx);
    }
    public function containerConstraints(ArrayValue|ObjectValue $value, mixed $specification, Context $ctx): mixed
    {
        $names = $this->typeValues($specification, $ctx, ['any', 'frozen']);
        $types = array_values(array_filter($names, static fn (mixed $type): bool => $type instanceof TypeValue));
        if ($types !== [] && !in_array('any', $names, true)) {
            foreach ($value instanceof ArrayValue ? $value->items : $value->values() as $item) {
                if (!in_array($this->valueType($item), $types, true)) {
                    fail('TypeError', 'Content type mismatch');
                }
            }
        }
        $constraint = in_array('any', $names, true) ? null : ($types !== [] ? $types : $value->constraint);
        if ($value->constraint !== null && $value->constraint !== $constraint) {
            fail('TypeError', 'Cannot change existing content constraints');
        }
        $value->constraint = $constraint;
        $value->locked = $value->locked || in_array('frozen', $names, true);
        return $value;
    }
    public function namespaceConstraints(NamespaceValue $value, mixed $specification, Context $ctx): NamespaceValue
    {
        if ($specification === 'frozen') {
            $value->locked = true;
            return $value;
        }
        if (!$specification instanceof ObjectValue) {
            fail('TypeError', 'Expected per-key namespace constraints or frozen');
        }
        if ($value->locked) {
            fail('TypeError', 'Namespace is frozen');
        }
        $assignments = [];
        $changes = [];
        foreach ($specification->keys() as $key) {
            if (!$value->values->has($key)) {
                fail('KeyError', $key);
            }
            if ($value->constraints->has($key)) {
                fail('TypeError', 'Cannot redefine constraint');
            }
            $specs = array_map(static fn (mixed $type): TypeSpec => new TypeSpec($type), $this->typeValues($specification[$key], $ctx, ['any', 'auto', 'const']));
            [$resolved, $pending] = $this->prepareResolved($specs, $value->values[$key], $ctx);
            $assignments[] = [$key, $resolved];
            array_push($changes, ...$pending);
        }
        $this->commitConstraints($changes);
        foreach ($assignments as [$key, $resolved]) {
            $value->constraints[$key] = $resolved;
        }
        return $value;
    }
}

trait FunctionCalls
{
    public function isCallable(mixed $function, array &$active = []): bool
    {
        if ($function instanceof ExportFunction && $function->syntax) {
            return false;
        }
        $type = $function instanceof Instance || $function instanceof ArrayValue || $function instanceof ObjectValue || $function instanceof NamespaceValue ? $function->typeObject : null;
        if ($type !== null && !$type->builtin && $type->members->has('call')) {
            $id = spl_object_id($function);
            if (isset($active[$id])) {
                return false;
            }
            $active[$id] = true;
            return $this->isCallable($type->members['call'], $active);
        }
        return $function instanceof TypeValue || $function instanceof FunctionValue || $function instanceof PartialFactory || $function instanceof PartialFunction || $function instanceof BoundFunction || $function instanceof VmCallable || $function instanceof NativeValue && $this->nativeCallable($function->value);
    }
    public function applyArguments(array $arguments, Context $ctx): array
    {
        $evaluated = array_map(fn (mixed $value): mixed => $this->evaluate($value, $ctx), $arguments);
        $positional = [];
        $named = new ObjectValue();
        $seenObject = false;
        foreach ($evaluated as $value) {
            if ($value instanceof ArrayValue) {
                if ($seenObject) {
                    fail('TypeError', 'Array cannot follow object in apply');
                }
                array_push($positional, ...$value->items);
            } elseif ($value instanceof ObjectValue) {
                $seenObject = true;
                foreach ($value->keys() as $key) {
                    $named[$key] = $value[$key];
                }
            } else {
                fail('TypeError', 'Apply requires array or object');
            }
        }
        return [$positional, $named];
    }
    public function call(mixed $function, array $args, ObjectValue $kwargs, Context $ctx): mixed
    {
        if (!$this->isCallable($function)) {
            fail('TypeError', 'Expected a callable value');
        }
        $type = $function instanceof Instance || $function instanceof ArrayValue || $function instanceof ObjectValue || $function instanceof NamespaceValue ? $function->typeObject : null;
        if ($type !== null && !$type->builtin && $type->members->has('call')) {
            return $this->call($type->members['call'], [$function, ...$args], $kwargs, $ctx);
        }
        if ($function instanceof BoundFunction) {
            return $this->call($function->target, [$function->receiver, ...$args], $kwargs, $ctx);
        }
        if ($function instanceof VmCallable) {
            return $function->vmCall($this, $args, $kwargs, $ctx);
        }
        if ($function instanceof NativeValue) {
            return $this->nativeCall($function, $args, $kwargs, $ctx);
        }
        $underlying = $function;
        while ($underlying instanceof PartialFactory || $underlying instanceof PartialFunction) {
            $underlying = $underlying->target;
        }
        if ($underlying instanceof FunctionValue && $underlying->interpreter !== $this) {
            return $underlying->interpreter->call($function, $args, $kwargs, $ctx);
        }
        if ($function instanceof TypeValue) {
            return $this->constructType($function, $args, $kwargs, $ctx);
        }
        if ($function instanceof PartialFactory) {
            $local = $ctx->with(scope: new NamespaceValue($function->closure));
            $extra = new ObjectValue();
            foreach (parameters($function->target) as $parameter) {
                $extra[$parameter->name] = $parameter->types;
            }
            return new PartialFunction($function->target, clone $this->bindArguments($function->parameters, $args, $kwargs, $local, $extra));
        }
        if ($function instanceof PartialFunction) {
            foreach ($kwargs->keys() as $key) {
                if ($function->fixed->has($key)) {
                    fail('TypeError', 'Cannot override a fixed argument');
                }
            }
            $named = clone $kwargs;
            $position = 0;
            $variadic = [];
            foreach (parameters($function) as $parameter) {
                if ($parameter->option === '*') {
                    $variadic = array_slice($args, $position);
                    $position = count($args);
                    break;
                }
                if ($parameter->option === '**' || $position === count($args)) {
                    break;
                }
                if ($named->has($parameter->name)) {
                    fail('TypeError', 'Argument supplied twice: ' . $parameter->name);
                }
                $named[$parameter->name] = $args[$position++];
            }
            if ($position < count($args)) {
                fail('TypeError', 'Unexpected positional arguments');
            }
            foreach ($function->fixed->keys() as $key) {
                $named[$key] = $function->fixed[$key];
            }
            return $variadic === [] ? $this->call($function->target, [], $named, $ctx) : $this->callWithVarargs($function->target, $named, $variadic, $ctx);
        }
        if ($function instanceof FunctionValue) {
            $local = new Context(new NamespaceValue($function->closure), previous: $ctx->previous, inFunction: true, document: $function->document, compiled: $function->compiled);
            $this->bindArguments($function->parameters(), $args, $kwargs, $local);
            return $this->executeFunction($function, $local);
        }
        fail('TypeError', 'Value is not callable');
    }
    public function callWithVarargs(mixed $function, ObjectValue $named, array $variadic, Context $ctx): mixed
    {
        if ($function instanceof BoundFunction) {
            $first = $function->target->parameters()[0] ?? null;
            if ($first === null || $first->option === '**') {
                fail('TypeError', 'Unexpected positional receiver');
            }
            if ($first->option === '*') {
                return $this->callWithVarargs($function->target, $named, [$function->receiver, ...$variadic], $ctx);
            }
            if ($named->has($first->name)) {
                fail('TypeError', 'Argument supplied twice: ' . $first->name);
            }
            $merged = clone $named;
            $merged[$first->name] = $function->receiver;
            return $this->callWithVarargs($function->target, $merged, $variadic, $ctx);
        }
        if ($function instanceof PartialFunction) {
            foreach ($named->keys() as $key) {
                if ($function->fixed->has($key)) {
                    fail('TypeError', 'Cannot override a fixed argument');
                }
            }
            $merged = clone $named;
            foreach ($function->fixed->keys() as $key) {
                $merged[$key] = $function->fixed[$key];
            }
            return $this->callWithVarargs($function->target, $merged, $variadic, $ctx);
        }
        if (!$function instanceof FunctionValue) {
            fail('TypeError', 'Variadic forwarding requires a function');
        }
        $local = new Context(new NamespaceValue($function->closure), previous: $ctx->previous, inFunction: true, document: $function->document, compiled: $function->compiled);
        $remaining = clone $named;
        foreach ($function->parameters() as $parameter) {
            if ($parameter->option === '*') {
                $value = new ArrayValue($variadic);
            } elseif ($parameter->option === '**') {
                $value = $remaining;
                $remaining = new ObjectValue();
            } elseif ($remaining->has($parameter->name)) {
                $value = $remaining[$parameter->name];
                unset($remaining[$parameter->name]);
            } elseif ($parameter->hasDefault) {
                $value = $this->evaluate($parameter->default, $local);
            } else {
                fail('TypeError', 'Missing argument: ' . $parameter->name);
            }
            $this->write(new ReferenceValue($local->scope, $parameter->name, 'variable', $parameter->types), $value, $local);
        }
        if (count($remaining) !== 0) {
            fail('TypeError', 'Unexpected arguments');
        }
        return $this->executeFunction($function, $local);
    }
    public function executeFunction(FunctionValue $function, Context $local): mixed
    {
        try {
            $result = $this->sequence($function->definition->code, $local);
        } catch (ReturnSignal $signal) {
            $result = $signal->value;
        }
        try {
            $this->checkTypes($function->definition->return_types, $result, $local);
        } catch (SpoonError $error) {
            $this->functionTypeError('Return value', $function->definition->return_types, $result, $error);
        }
        return $result;
    }
    public function compileFunction(mixed $function): FunctionValue
    {
        if (!$function instanceof FunctionValue) {
            fail('TypeError', 'compile requires a Spoon function');
        }
        if ($function->compiled !== null) {
            return $function;
        }
        $copy = clone $function;
        $copy->definition = new Node('definition', array_replace($function->definition->fields, ['code' => literal($function->definition->code)]));
        $copy->compiled = new CompileCache();
        foreach ($copy->definition->code->items as $command) {
            if ($command instanceof ArrayValue && is_string($command->items[0] ?? null) && !isset($this->syntax[$command[0]])) {
                $key = spl_object_id($command) . ':' . serialize($this->types->keys());
                $copy->compiled->entries[$key] = [$command, (new Parser($command, $this->types->keys()))->command()];
            }
        }
        return $copy;
    }
    public function loopValues(mixed $value, string $mode, mixed $target, ArrayValue $code, Context $ctx, string $operator): mixed
    {
        $results = new ArrayValue();
        $last = null;
        foreach ($this->iterate($value, $ctx) as $index => $item) {
            $local = $ctx->with(previous: $index, loopDepth: $ctx->loopDepth + 1);
            if ($mode === '=>') {
                $this->write($this->reference($target, $local, true), $item, $local);
            } else {
                $this->expand($target, $item, $local);
            }
            try {
                $result = $this->sequence($code, $local);
            } catch (ContinueSignal) {
                continue;
            } catch (BreakSignal $signal) {
                return $operator === 'each' ? $signal->value : $results;
            }
            if ($operator === 'map' || $operator === 'filter' && boolean($result)) {
                $results[] = $operator === 'filter' ? $item : $result;
            }
            $last = $result;
        }
        return $operator === 'each' ? $last : $results;
    }
    public function bindSyntax(string $name, array $arguments, Context $ctx): mixed
    {
        if ($arguments === []) {
            fail('TypeError', $name . ' expects a function');
        }
        $target = $this->evaluate($arguments[0], $ctx);
        if ($name === 'bind' && count($arguments) === 2 && $target instanceof VmCallable) {
            return new BoundFunction($target, $this->evaluate($arguments[1], $ctx));
        }
        $parameters = parameters($target);
        if (!($target instanceof FunctionValue || $target instanceof PartialFactory || $target instanceof PartialFunction || $target instanceof BoundFunction) || $parameters === null) {
            fail('TypeError', $name . ' requires a Spoon function with named parameters');
        }
        if ($name === 'binder') {
            $selected = parse_parameters(array_slice($arguments, 1), $this->types->keys());
            $available = new ObjectValue();
            foreach ($parameters as $parameter) {
                $available[$parameter->name] = $parameter;
            }
            foreach ($selected as $parameter) {
                if ($parameter->option !== null || !$available->has($parameter->name) || $available[$parameter->name]->option !== null) {
                    fail('TypeError', 'Unknown or variadic partial parameter: ' . $parameter->name);
                }
                if ($parameter->hasDefault) {
                    $parameter->default = new Immediate($this->evaluate($parameter->default, $ctx));
                }
            }
            return new PartialFactory($target, $selected, $ctx->scope);
        }
        if ($name === 'bind_apply') {
            [$positional, $named] = $this->applyArguments(array_slice($arguments, 1), $ctx);
        } else {
            $positional = array_map(fn (mixed $value): mixed => $this->evaluate($value, $ctx), array_slice($arguments, 1));
            $named = new ObjectValue();
        }
        $available = array_values(array_filter($parameters, static fn (Parameter $parameter): bool => $parameter->option === null));
        if (count($positional) > count($available)) {
            fail('TypeError', 'Cannot fix a variadic or unexpected argument');
        }
        $fixed = new ObjectValue();
        foreach ($positional as $index => $value) {
            $fixed[$available[$index]->name] = $value;
        }
        foreach ($named->keys() as $key) {
            if ($fixed->has($key)) {
                fail('TypeError', 'Argument supplied twice: ' . $key);
            }
            if (!array_any($available, static fn (Parameter $parameter): bool => $parameter->name === $key)) {
                fail('TypeError', 'Unknown or already fixed argument: ' . $key);
            }
            $fixed[$key] = $named[$key];
        }
        $selected = [];
        foreach ($available as $parameter) {
            if ($fixed->has($parameter->name)) {
                $copy = clone $parameter;
                $copy->hasDefault = false;
                $selected[] = $copy;
            }
        }
        $this->bindValues($selected, $fixed, $ctx->with(scope: new NamespaceValue($ctx->scope)));
        return new PartialFunction($target, $fixed);
    }
    public function unbindReceiver(mixed $function): mixed
    {
        if ($function instanceof BoundFunction) {
            return $this->unbindReceiver($function->target);
        }
        if ($function instanceof PartialFunction) {
            $target = $this->unbindReceiver($function->target);
            return $target === $function->target ? $function : new PartialFunction($target, clone $function->fixed);
        }
        if ($function instanceof PartialFactory) {
            $target = $this->unbindReceiver($function->target);
            return $target === $function->target ? $function : new PartialFactory($target, $function->parameters, $function->closure);
        }
        if (!$function instanceof FunctionValue) {
            fail('TypeError', 'unbind_receiver requires a Spoon function');
        }
        return $function;
    }
}

trait Operations
{
    public function operation(string $operator, array $arguments, Context $ctx): mixed
    {
        if (count($arguments) === 2 && !token_in($operator, ['in', 'not_in', 'is', 'is_not', '?.', '?..', '?...']) && $this->valueType($arguments[0])?->root() !== $this->valueType($arguments[1])?->root()) {
            fail('TypeError', 'Operands must have the same type');
        }
        if (token_in($operator, ['is', 'is_not'])) {
            foreach ($arguments as $item) {
                if (token_in(kind($item), ['null', 'boolean', 'number', 'string'])) {
                    fail('TypeError', 'Identity requires reference values');
                }
            }
            return $operator === 'is' ? $arguments[0] === $arguments[1] : $arguments[0] !== $arguments[1];
        }
        if (token_in($operator, ['?.', '?..', '?...'])) {
            return $this->exists($arguments[0], $arguments[1], substr($operator, 1), $ctx);
        }
        if (token_in($operator, ['in', 'not_in'])) {
            $operation = $this->valueType($arguments[1])?->operations['in'] ?? null;
            if ($operation === null) {
                fail('TypeError', 'Membership unsupported');
            }
            $result = $operation($arguments[1], $arguments[0]);
            return $operator === 'in' ? $result : !boolean($result);
        }
        $type = $this->valueType($arguments[0]);
        if ($type?->members->has($operator)) {
            return $this->call($type->members[$operator], $arguments, new ObjectValue(), $ctx);
        }
        $values = array_map(static fn (mixed $value): mixed => $value instanceof Instance ? $value->payload : $value, $arguments);
        if ($operator === '<=>') {
            return spaceship(...$values);
        }
        if (!isset($type?->operations[$operator])) {
            fail('TypeError', kind($arguments[0]) . ' does not support ' . $operator);
        }
        return $type->operations[$operator](...$values);
    }
    public function installTypes(): void
    {
        foreach (explode(' ', 'null boolean number string array object binary function type namespace iterator stream native') as $name) {
            $type = new TypeValue($name);
            $type->builtin = true;
            $type->operations['=='] = static fn (mixed $left, mixed $right): bool => equal($left, $right);
            $type->operations['!='] = static fn (mixed $left, mixed $right): bool => !equal($left, $right);
            foreach (method_signatures()[$name] ?? [] as $method => $_) {
                $type->members[$method] = new MethodFunction($name, $method);
            }
            $type->members['init'] = new InitializationHook($type);
            $type->members['init_type'] = new InitializationHook($type, true);
            $this->types[$name] = $type;
        }
        foreach (['number', 'string', 'array'] as $name) {
            foreach (['<', '<=', '>', '>='] as $operator) {
                $this->types[$name]->operations[$operator] = static function (mixed $left, mixed $right) use ($operator): bool {
                    if (is_float($left) && is_nan($left) || is_float($right) && is_nan($right)) {
                        return false;
                    }
                    $comparison = order($left, $right);
                    return match ($operator) {
                        '<' => $comparison < 0, '<=' => $comparison <= 0, '>' => $comparison > 0, '>=' => $comparison >= 0
                    };
                };
            }
        }
        foreach (['array', 'object', 'string', 'binary'] as $name) {
            $this->types[$name]->operations['in'] = static fn (mixed $value, mixed $item): bool => contains($value, $item);
        }
        $number = $this->types['number'];
        $this->types['boolean']->operations['!'] = static fn (bool $value): bool => !$value;
        $number->operations['~'] = static fn (mixed $value): int => ~integer($value);
        foreach (['+', '-', '*', '**', '/', ':/', ':%', '%', '<<', '>>', '&', '|', '^'] as $operator) {
            $number->operations[$operator] = static function (int|float $left, int|float $right) use ($operator): int|float {
                if ($operator === '**') {
                    if ($left == 0 && $right < 0) {
                        fail('ZeroDivisionError', 'Zero cannot be raised to a negative power');
                    }
                    if ($left < 0 && is_finite($right) && floor($right) != $right) {
                        fail('ValueError', 'A negative base requires an integer exponent');
                    }
                }
                if (token_in($operator, ['/', ':/', ':%', '%']) && $right == 0) {
                    fail('ZeroDivisionError', 'division by zero');
                }
                if (token_in($operator, ['<<', '>>', '&', '|', '^'])) {
                    $left = integer($left);
                    $right = integer($right);
                    if (token_in($operator, ['<<', '>>']) && $right < 0) {
                        fail('ValueError', 'Negative shift count');
                    }
                }
                return match ($operator) {
                    '+' => $left + $right, '-' => $left - $right, '*' => $left * $right, '**' => $left ** $right,
                    '/' => $left / $right, ':/' => floor($left / $right), '%' => fmod($left, $right),
                    ':%' => ($remainder = fmod($left, $right)) != 0 && ($remainder < 0) !== ($right < 0) ? $remainder + $right : $remainder,
                    '<<' => $left << $right, '>>' => $left >> $right, '&' => $left & $right, '|' => $left | $right, '^' => $left ^ $right,
                };
            };
        }
        $this->types['string']->operations['+'] = static fn (string $left, string $right): string => $left . $right;
        $this->types['array']->operations['+'] = static fn (ArrayValue $left, ArrayValue $right): ArrayValue => new ArrayValue([...$left->items, ...$right->items]);
        foreach (['|' => 'union', '&' => 'intersection', '-' => 'difference', '^' => 'symmetric_difference'] as $operator => $name) {
            $this->types['object']->operations[$operator] = fn (ObjectValue $left, ObjectValue $right): mixed => $this->objectMethod($left, $name, [$right], $this->context);
        }
        foreach (['<', '<=', '>', '>='] as $operator) {
            $this->types['object']->operations[$operator] = static function (ObjectValue $left, ObjectValue $right) use ($operator): bool {
                $subset = array_diff($left->keys(), $right->keys()) === [];
                $superset = array_diff($right->keys(), $left->keys()) === [];
                return match ($operator) {
                    '<' => $subset && count($left) < count($right), '<=' => $subset, '>' => $superset && count($left) > count($right), '>=' => $superset
                };
            };
        }
        foreach ($this->types->keys() as $name) {
            $this->context->scope->values[$name] = $this->types[$name];
            unset($this->syntax[$name]);
        }
        $this->syntax['type'] = true;
    }
}

function contains(mixed $value, mixed $item): bool
{
    if ($value instanceof Instance) {
        $value = $value->payload;
    }
    if ($value instanceof ObjectValue) {
        if (!is_string($item)) {
            fail('TypeError', 'Object membership requires a string');
        }
        return $value->has($item);
    }
    if ($value instanceof ArrayValue) {
        foreach ($value->items as $candidate) {
            if (equal($item, $candidate)) {
                return true;
            }
        }
        return false;
    }
    if (is_string($value)) {
        if (!is_string($item)) {
            fail('TypeError', 'String membership requires a string');
        }
        return str_contains($value, $item);
    }
    if ($value instanceof BinaryValue) {
        if (!$item instanceof BinaryValue) {
            fail('TypeError', 'Binary membership requires binary');
        }
        return str_contains($value->bytes, $item->bytes);
    }
    fail('TypeError', 'Membership unsupported');
}

trait SyntaxFunctions
{
    public function syntaxCall(string $name, array $arguments, Context $ctx): mixed
    {
        if (token_in($name, ['if', 'while']) && ($arguments[0] ?? null) instanceof Immediate) {
            $arguments[0] = new ArrayValue([$arguments[0]]);
        }
        if (token_in($name, ['spoon', 'run', 'eval', 'exec'])) {
            $local = token_in($name, ['eval', 'exec']) ? $ctx->with(scope: new NamespaceValue($ctx->scope)) : $ctx->with();
            if ($name !== 'exec') {
                return $this->sequence(new ArrayValue($arguments), $local);
            }
            foreach ($arguments as $value) {
                $local->previous = $this->jsonEvaluate($value, $local);
            }
            return $local->previous;
        }
        if ($name === '') {
            return new ArrayValue(array_map(fn (mixed $value): mixed => $this->evaluate($value, $ctx), $arguments));
        }
        if ($name === '//') {
            return $ctx->previous;
        }
        if ($name === '!!') {
            if (count($arguments) < 2 || !$arguments[0] instanceof ArrayValue || !is_string($arguments[0]->items[0] ?? null)) {
                fail('SyntaxError', '!! expects a command and a handler');
            }
            try {
                return $this->evaluate($arguments[0], $ctx);
            } catch (SpoonError $error) {
                return $this->handle($error, array_slice($arguments, 1), $ctx);
            }
        }
        if ($name === 'throw') {
            if ($arguments === []) {
                fail('TypeError', 'throw requires an error name');
            }
            $values = array_map(fn (mixed $value): mixed => $this->evaluate($value, $ctx), $arguments);
            if (!is_string($values[0])) {
                fail('TypeError', 'Error name must be string');
            }
            throw new SpoonError($values[0], array_slice($values, 1));
        }
        if ($name === 'compile') {
            if (count($arguments) !== 1) {
                fail('TypeError', 'compile expects one function');
            }
            return $this->compileFunction($this->evaluate($arguments[0], $ctx));
        }
        if ($name === 'print' || $name === 'printf' || $name === 'sprintf') {
            $values = $arguments === [] ? [$ctx->previous] : array_map(fn (mixed $value): mixed => $this->evaluate($value, $ctx), $arguments);
            $text = $name === 'print' ? implode(' ', array_map(display(...), $values)) : formatted(...($arguments === [] ? [] : $values));
            if ($name === 'sprintf') {
                return $text;
            }
            fwrite($this->stdout, $text . "\n");
            return $ctx->previous;
        }
        if ($name === 'format' || $name === '%%') {
            if ($arguments === []) {
                fail('TypeError', 'Expected template string');
            }
            $values = array_map(fn (mixed $value): mixed => $this->evaluate($value, $ctx), $arguments);
            if (!is_string($values[0])) {
                fail('TypeError', 'Template must be string');
            }
            if ($name === '%%') {
                $template = $this->call($this->evaluate(new ArrayValue(['gettext']), $ctx), [$values[0]], new ObjectValue(), $ctx);
                if (!is_string($template)) {
                    fail('TypeError', 'gettext must return string');
                }
                return formatted($template, ...array_slice($values, 1));
            }
            $local = $ctx->with(scope: new NamespaceValue($ctx->scope));
            foreach (array_slice($values, 1) as $index => $value) {
                $local->scope->values['$' . ($index + 1)] = $value;
            }
            return $this->formatTemplate($values[0], $local);
        }
        if (token_in($name, ['return', 'break', 'continue'])) {
            if ($name === 'return' && !$ctx->inFunction) {
                fail('SyntaxError', 'return outside a function');
            }
            if ($name !== 'return' && $ctx->loopDepth === 0) {
                fail('SyntaxError', $name . ' outside a loop');
            }
            $value = $arguments === [] ? $ctx->previous : $this->expression($arguments, $ctx);
            throw match ($name) {
                'return' => new ReturnSignal($value), 'break' => new BreakSignal($value), 'continue' => new ContinueSignal($value)
            };
        }
        if ($name === 'if') {
            return $this->node(parse_branches($arguments), $ctx);
        }
        if (token_in($name, ['for', 'while', 'try'])) {
            return $this->control($name, $arguments, $ctx);
        }
        if (token_in($name, ['input', 'confirm', 'alert'])) {
            if (count($arguments) !== 1) {
                fail('TypeError', $name . ' requires one message');
            }
            $message = $this->evaluate($arguments[0], $ctx);
            if (!is_string($message)) {
                fail('TypeError', 'Message must be string');
            }
            if ($name === 'alert') {
                ($this->alert)($message);
                return $message;
            }
            if ($name === 'confirm') {
                $answer = ($this->confirm)($message);
                if (!is_bool($answer)) {
                    fail('TypeError', 'confirm must return boolean');
                }
                return $answer;
            }
            $answer = ($this->prompt)($message);
            if ($answer === null) {
                fail('CancelledError', 'Input cancelled');
            }
            if (!is_string($answer)) {
                fail('TypeError', 'prompt must return string or null');
            }
            return scalar_text($answer);
        }
        if (token_in($name, ['environ', 'require', 'import', 'file_read', 'file_write', 'file_request', 'file_open', 'file_close'])) {
            return $this->host->syntax($this, $name, $arguments, $ctx);
        }
        if (token_in($name, ['native_import', 'native_eval', 'native_callback'])) {
            return $this->nativeSyntax($name, $arguments, $ctx);
        }
        if ($name === 'json_parse') {
            if (count($arguments) < 1 || count($arguments) > 2) {
                fail('TypeError', 'Expected value and options');
            }
            $values = array_map(fn (mixed $value): mixed => $this->evaluate($value, $ctx), $arguments);
            if (!is_string($values[0])) {
                fail('TypeError', 'json_parse expects string');
            }
            if (isset($values[1]) && !$values[1] instanceof ObjectValue) {
                fail('TypeError', 'JSON options must be an object');
            }
            return $this->jsonEvaluate(loads($values[0]), $ctx);
        }
        if ($name === 'json_stringify' || $name === 'json_serialize') {
            if (count($arguments) < 1 || count($arguments) > 2) {
                fail('TypeError', 'Expected value and options');
            }
            $values = array_map(fn (mixed $value): mixed => $this->evaluate($value, $ctx), $arguments);
            $options = $values[1] ?? new ObjectValue();
            if (!$options instanceof ObjectValue) {
                fail('TypeError', 'JSON options must be an object');
            }
            $serialize = $name === 'json_serialize';
            $code = $this->call($this->member($values[0], 'to_json_code', '.', $ctx), [$values[0], $serialize], new ObjectValue(), $ctx);
            return dumps($serialize ? new ArrayValue(['spoon', $code]) : $code, $options);
        }
        if ($name === 'type') {
            return count($arguments) === 1 ? $this->valueType($this->evaluate($arguments[0], $ctx)) : $this->defineType($arguments, $ctx);
        }
        if (token_in($name, ['pos', 'neg', 'not', 'inv', 'int', 'abs', 'callable'])) {
            $value = $arguments === [] ? $ctx->previous : $this->expression($arguments, $ctx);
            if ($name === 'callable') {
                return $this->isCallable($value);
            }
            $raw = $value instanceof Instance ? $value->payload : $value;
            if ($name === 'not') {
                return !boolean($raw);
            }
            if (kind($raw) !== 'number') {
                fail('TypeError', $name . ' requires number');
            }
            return match ($name) {
                'pos' => +$raw, 'neg' => -$raw, 'inv' => ~integer($raw), 'int' => truncate_number($raw), 'abs' => abs($raw)
            };
        }
        if (token_in($name, ['range', 'zip', 'product', 'deepcopy', 'delete'])) {
            return $this->utility($name, $arguments, $ctx);
        }
        if (token_in($name, ['binder', 'bind', 'bind_apply'])) {
            return $this->bindSyntax($name, $arguments, $ctx);
        }
        if ($name === 'unbind_receiver') {
            if (count($arguments) !== 1) {
                fail('TypeError', 'unbind_receiver expects one function');
            }
            return $this->unbindReceiver($this->evaluate($arguments[0], $ctx));
        }
        $exported = $ctx->scope->find($name)?->values->get($name);
        if ($exported instanceof ExportFunction && $exported->syntax) {
            return $exported->vmCall($this, $arguments, new ObjectValue(), $ctx);
        }
        fail('NameError', 'Unknown syntax function: ' . $name);
    }
    public function handle(SpoonError $error, array $handler, Context $ctx): mixed
    {
        $raw = $handler[0];
        if ($raw instanceof ObjectValue) {
            if (count($handler) !== 1 || in_array(null, $raw->values(), true)) {
                fail('SyntaxError', 'Invalid error map');
            }
            if (!$raw->has($error->name)) {
                throw $error;
            }
            $raw = $raw[$error->name];
            $handler = [$raw];
        }
        $local = $ctx->with(error: $error, previous: $error->value());
        if (is_string($raw)) {
            throw new SpoonError($raw, array_map(fn (mixed $value): mixed => $this->evaluate($value, $local), array_slice($handler, 1)));
        }
        if (count($handler) !== 1 || !$raw instanceof ArrayValue || !is_string($raw->items[0] ?? null)) {
            fail('SyntaxError', 'Expected error name or command handler');
        }
        return $this->evaluate($raw, $local);
    }
    public function control(string $name, array $arguments, Context $ctx): mixed
    {
        if ($name === 'for') {
            if (count($arguments) !== 4 || !token_in($arguments[1], ['=>', '=>>']) || !$arguments[3] instanceof ArrayValue) {
                fail('SyntaxError', 'for expects iterable, binding, target and code');
            }
            $value = $this->evaluate($arguments[0], $ctx);
            $target = $arguments[1] === '=>' ? parse_target($arguments[2], $this->types->keys()) : parse_parameters($arguments[2], $this->types->keys());
            $last = null;
            $index = 0;
            foreach ($this->iterate($value, $ctx) as $item) {
                $local = $ctx->with(previous: $index++, loopDepth: $ctx->loopDepth + 1);
                if ($arguments[1] === '=>') {
                    $this->write($this->reference($target, $local, true), $item, $local);
                } else {
                    $this->expand($target, $item, $local);
                }
                try {
                    $last = $this->sequence($arguments[3], $local);
                } catch (ContinueSignal) {
                    continue;
                } catch (BreakSignal $signal) {
                    return $signal->value;
                }
            }
            return $last;
        }
        if ($name === 'while') {
            if (count($arguments) !== 2 || !$arguments[1] instanceof ArrayValue) {
                fail('SyntaxError', 'while expects condition and code');
            }
            $local = $ctx->with(loopDepth: $ctx->loopDepth + 1);
            $index = 0;
            while (true) {
                $raw = $arguments[0];
                $result = $raw instanceof ArrayValue && !is_string($raw->items[0] ?? null) ? $this->expression($raw->items, $local) : $this->evaluate($raw, $local);
                if (!boolean($result)) {
                    return $local->previous;
                }
                $local->previous = $index++;
                try {
                    $this->sequence($arguments[1], $local);
                } catch (ContinueSignal $signal) {
                    $local->previous = $signal->value;
                } catch (BreakSignal $signal) {
                    return $signal->value;
                }
            }
        }
        if (!in_array(count($arguments), [3, 5], true) || !$arguments[0] instanceof ArrayValue) {
            fail('SyntaxError', 'try expects code and catch/finally');
        }
        $clauses = [];
        for ($index = 1; $index < count($arguments); $index += 2) {
            $key = $arguments[$index];
            $code = $arguments[$index + 1];
            if (!token_in($key, ['catch', 'finally']) || isset($clauses[$key]) || isset($clauses['finally']) || !$code instanceof ArrayValue) {
                fail('SyntaxError', 'Invalid try clauses');
            }
            $clauses[$key] = $code;
        }
        $local = $ctx->with();
        try {
            try {
                return $this->sequence($arguments[0], $local);
            } catch (SpoonError $error) {
                if (!isset($clauses['catch'])) {
                    throw $error;
                }
                return $this->sequence($clauses['catch'], $local->with(error: $error, previous: $error->value()));
            }
        } finally {
            if (isset($clauses['finally'])) {
                $this->sequence($clauses['finally'], $local);
            }
        }
    }
    public function utility(string $name, array $arguments, Context $ctx): mixed
    {
        if ($name === 'delete') {
            if (count($arguments) !== 1) {
                fail('TypeError', 'delete expects one reference');
            }
            $target = parse_target($arguments[0]);
            $scoped = token_in($target->root->value, ['local', 'outer', 'global']);
            if (count($target->steps) !== ($scoped ? 1 : 0) || $target->types !== []) {
                fail('SyntaxError', 'delete only accepts a variable');
            }
            $reference = $this->reference($target, $ctx, true);
            $owner = $reference->owner;
            $key = $reference->key;
            if ($owner->locked || array_any($owner->constraints->get($key, []), static fn (TypeSpec $spec): bool => $spec->head === 'const')) {
                fail('TypeError', 'Cannot delete const');
            }
            if (!$owner->values->has($key)) {
                fail('NameError', 'Undefined variable: ' . $key);
            }
            $existing = $owner->values[$key];
            if ($existing instanceof TypeValue && $owner === $owner->globalScope() && $existing->name === $key) {
                if ($existing->builtin) {
                    fail('TypeError', 'Built-in type names are read-only');
                }
                if ($this->types->get($key) === $existing) {
                    unset($this->types[$key]);
                }
            }
            unset($owner->values[$key], $owner->constraints[$key]);
            return $ctx->previous;
        }
        $values = array_map(fn (mixed $value): mixed => $this->evaluate($value, $ctx), $arguments);
        if ($name === 'range') {
            if (count($values) < 1 || count($values) > 3) {
                fail('TypeError', 'range expects 1 to 3 integers');
            }
            $numbers = array_map(integer(...), $values);
            [$start, $stop, $step] = count($numbers) === 1 ? [0, $numbers[0], 1] : [$numbers[0], $numbers[1], $numbers[2] ?? 1];
            if ($step === 0) {
                fail('ValueError', 'range step must not be zero');
            }
            $factory = static function () use ($start, $stop, $step): \Generator {
                for ($value = $start; $step > 0 ? $value < $stop : $value > $stop; $value += $step) {
                    yield $value;
                }
            };
            return new IteratorValue($factory(), $factory);
        }
        if ($name === 'zip') {
            $result = new ArrayValue();
            if ($values === []) {
                return $result;
            }
            $iterators = array_map(fn (mixed $value): \Iterator => $this->iterate($value, $ctx), $values);
            while (true) {
                $row = [];
                foreach ($iterators as $iterator) {
                    if (!$iterator->valid()) {
                        return $result;
                    }
                    $row[] = $iterator->current();
                    $iterator->next();
                }
                $result[] = new ArrayValue($row);
            }
        }
        if ($name === 'product') {
            foreach (array_slice($values, 1) as $value) {
                if (!$this->isReiterable($value, $ctx)) {
                    fail('TypeError', 'Inner product inputs must be reiterable');
                }
            }
            $walk = function (int $depth, array $prefix) use (&$walk, $values, $ctx): \Generator {
                if ($depth === count($values)) {
                    yield new ArrayValue($prefix);
                    return;
                }
                foreach ($this->iterate($values[$depth], $ctx) as $item) {
                    yield from $walk($depth + 1, [...$prefix, $item]);
                }
            };
            return new IteratorValue($walk(0, []));
        }
        if (count($values) < 1 || count($values) > 2) {
            fail('TypeError', 'deepcopy expects value and optional callback');
        }
        $memo = new \SplObjectStorage();
        $copy = function (mixed $value) use (&$copy, $values, $ctx, $memo): mixed {
            if (is_object($value) && $memo->offsetExists($value)) {
                return $memo[$value];
            }
            $result = count($values) === 2 ? $this->call($values[1], [$value], new ObjectValue(), $ctx) : $this->builtinMethod(kind($value), 'copy', [$value], $ctx);
            if (is_object($value)) {
                $memo[$value] = $result;
            }
            if ($result !== $value) {
                if ($result instanceof ArrayValue) {
                    $replacement = array_map($copy, $value->items);
                    foreach ($replacement as $item) {
                        $this->validateContent($result, $item);
                    }
                    $result->items = $replacement;
                }
                if ($result instanceof ObjectValue) {
                    $replacement = new ObjectValue();
                    foreach ($value->keys() as $key) {
                        $replacement[$key] = $copy($value[$key]);
                    }
                    foreach ($replacement->keys() as $key) {
                        $this->validateContent($result, $replacement[$key]);
                    }
                    $result->clear();
                    foreach ($replacement->keys() as $key) {
                        $result[$key] = $replacement[$key];
                    }
                }
            }
            return $result;
        };
        return $copy($values[0]);
    }
}

function display(mixed $value, array &$active = [], bool $nested = false): string
{
    if ($value instanceof Instance) {
        return $nested ? display(new ArrayValue([$value->typeObject->name, $value->payload]), $active, true) : display($value->payload, $active);
    }
    if (is_string($value)) {
        return $value;
    }
    if (!$nested && ($value instanceof ArrayValue || $value instanceof ObjectValue) && $value->constraint !== null && $value->constraint !== []) {
        $value = new ArrayValue([kind($value), $value, new ArrayValue(array_map(static fn (mixed $type): string => ':' . (is_string($type) ? $type : $type->name), $value->constraint))]);
    }
    if ($value instanceof ArrayValue || $value instanceof ObjectValue) {
        $id = spl_object_id($value);
        if (isset($active[$id])) {
            fail('ValueError', 'Circular value');
        }
        $active[$id] = true;
        try {
            $parts = [];
            foreach ($value as $key => $item) {
                $quote = is_string($item) || $item instanceof BinaryValue || $item instanceof NativeValue || kind($item) === 'function' || is_object($item) && !$item instanceof ArrayValue && !$item instanceof ObjectValue && !$item instanceof Instance && !$item instanceof TypeValue;
                $text = $quote ? json_encode(is_string($item) ? $item : display($item, $active, true), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) : display($item, $active, true);
                $parts[] = $value instanceof ObjectValue ? json_encode((string)$key, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . ':' . $text : $text;
            }
            return $value instanceof ObjectValue ? '{' . implode(',', $parts) . '}' : '[' . implode(',', $parts) . ']';
        } finally {
            unset($active[$id]);
        }
    }
    if (is_float($value) && !is_finite($value)) {
        return is_nan($value) ? 'NaN' : ($value > 0 ? 'Infinity' : '-Infinity');
    }
    if ($value instanceof BinaryValue) {
        return '<' . byte_encode($value->bytes) . '>';
    }
    if ($value instanceof NativeValue) {
        $raw = $value->value;
        try {
            $text = is_string($raw) ? byte_encode($raw) : (is_scalar($raw) || $raw === null ? var_export($raw, true) : (is_object($raw) && method_exists($raw, '__toString') ? (string)$raw : get_debug_type($raw)));
        } catch (\Throwable) {
            $text = get_debug_type($raw);
        }
        return '`' . $text . '`';
    }
    if ($value instanceof TypeValue) {
        return '["type",' . json_encode($value->name, JSON_THROW_ON_ERROR) . ']';
    }
    if (kind($value) === 'function') {
        return function_display($value);
    }
    if (is_object($value)) {
        return '<' . kind($value) . '>';
    }
    return json_encode($value, JSON_THROW_ON_ERROR);
}
function function_display(mixed $value): string
{
    $fixed = new ObjectValue();
    $receivers = new ObjectValue();
    $factory = null;
    $current = $value;
    while ($current instanceof BoundFunction || $current instanceof PartialFunction || $current instanceof PartialFactory) {
        if ($current instanceof BoundFunction) {
            $parameters = parameters($current->target);
            if ($parameters !== null && $parameters !== []) {
                $receivers[$parameters[0]->name] = $current->receiver;
            }
        }
        if ($current instanceof PartialFunction) {
            foreach ($current->fixed->keys() as $key) {
                $fixed[$key] = $current->fixed[$key];
            }
        }
        if ($current instanceof PartialFactory) {
            $factory = $current->parameters;
        }
        $current = $current->target;
    }
    if (!$current instanceof FunctionValue) {
        return '<function>';
    }
    $types = static function (array $specs): string {
        $parts = [];
        foreach ($specs as $spec) {
            $parts[] = ' :' . ($spec->head instanceof TypeValue ? $spec->head->name : (is_string($spec->head) ? $spec->head : display($spec->head)));
        }
        return implode('', $parts);
    };
    $short = static function (mixed $value): string {
        $text = token_in(kind($value), ['array', 'object']) ? '<' . kind($value) . ' ...>' : (token_in(kind($value), ['null', 'boolean', 'number', 'string']) ? (is_string($value) ? json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) : display($value)) : '<' . kind($value) . '>');
        return mb_strlen($text, 'UTF-8') > 12 ? mb_substr($text, 0, 9, 'UTF-8') . '...' : $text;
    };
    $parameters = [];
    foreach ($current->parameters() as $parameter) {
        $text = ($parameter->option ?? '') . $parameter->name . $types($parameter->types);
        if ($receivers->has($parameter->name)) {
            $text .= '=' . $short($receivers[$parameter->name]) . ' [receiver]';
        } elseif ($fixed->has($parameter->name)) {
            $text .= '=' . $short($fixed[$parameter->name]) . ' [fixed]';
        } elseif ($parameter->hasDefault) {
            $text .= '=' . $short($parameter->default instanceof Immediate ? $parameter->default->value : $parameter->default);
        }
        $parameters[] = $text;
    }
    $label = $current->compiled !== null ? 'function compiled' : 'function';
    if ($factory !== null) {
        $label .= ' binder(' . implode(', ', array_map(static fn (Parameter $parameter): string => $parameter->name, $factory)) . ')';
    }
    return '<' . $label . ' (' . implode(', ', $parameters) . ')' . $types($current->definition->return_types) . '>';
}
function dumps(mixed $value, ?ObjectValue $options = null): string
{
    $indent = $options?->get('indent');
    $ascii = $options?->get('ensure_ascii', false) ?? false;
    if ($indent !== null && (!is_int($indent) || $indent < 0)) {
        fail('TypeError', 'Invalid indent');
    }
    if (!is_bool($ascii)) {
        fail('TypeError', 'ensure_ascii must be boolean');
    }
    $active = new \SplObjectStorage();
    $encode = static function (mixed $item, int $depth) use (&$encode, $indent, $ascii, $active): string {
        if (is_string($item)) {
            return json_encode(scalar_text($item), JSON_UNESCAPED_SLASHES | ($ascii ? 0 : JSON_UNESCAPED_UNICODE) | JSON_THROW_ON_ERROR);
        }
        if ($item === null || is_bool($item) || is_int($item) || is_float($item)) {
            return display($item);
        }
        if (!$item instanceof ArrayValue && !$item instanceof ObjectValue) {
            fail('TypeError', 'to_json_code must return JSON code');
        }
        if ($active->offsetExists($item)) {
            fail('ValueError', 'Circular JSON code');
        } $active->offsetSet($item);
        try {
            $object = $item instanceof ObjectValue;
            $parts = [];
            foreach ($item as $key => $child) {
                $parts[] = ($object ? $encode((string)$key, $depth + 1) . ($indent === null ? ':' : ': ') : '') . $encode($child, $depth + 1);
            }
            $open = $object ? '{' : '[';
            $close = $object ? '}' : ']';
            if ($parts === []) {
                return $open . $close;
            }
            if ($indent === null) {
                return $open . implode(',', $parts) . $close;
            }
            return $open . "\n" . str_repeat(' ', ($depth + 1) * $indent) . implode(",\n" . str_repeat(' ', ($depth + 1) * $indent), $parts) . "\n" . str_repeat(' ', $depth * $indent) . $close;
        } finally {
            $active->offsetUnset($item);
        }
    };
    return $encode($value, 0);
}

function formatted(mixed $template = null, mixed ...$values): string
{
    if (!is_string($template)) {
        fail('TypeError', 'Expected a format string');
    }
    $index = 0;
    $positional = null;
    $result = preg_replace_callback('/%%|%(?:([0-9]+)\$)?([-+0]*[0-9]*(?:\.[0-9]+)?[dioxXeEfFgGcs])|%/', static function (array $match) use ($values, &$index, &$positional): string {
        if ($match[0] === '%%') {
            return '%';
        }
        if (!isset($match[2])) {
            fail('ValueError', 'Invalid format');
        }
        $explicit = $match[1] !== '';
        if ($positional !== null && $positional !== $explicit) {
            fail('ValueError', 'Cannot mix positional and sequential formats');
        }
        $positional = $explicit;
        $at = $explicit ? (int)$match[1] - 1 : $index++;
        if ($at < 0 || $at >= count($values)) {
            fail('TypeError', 'Format argument index out of range');
        }
        $spec = $match[2];
        $tag = substr($spec, -1);
        $value = $values[$at];
        if ($tag === 's' || $tag === 'c') {
            if ($tag === 's') {
                $text = display($value);
            } elseif (is_string($value)) {
                if (mb_strlen($value, 'UTF-8') !== 1) {
                    fail('TypeError', '%c requires one character');
                } $text = $value;
            } else {
                $point = integer($value);
                if ($point < 0 || $point > 0x10ffff || $point >= 0xd800 && $point <= 0xdfff) {
                    fail('ValueError', 'Invalid Unicode code point');
                } $text = mb_chr($point, 'UTF-8');
            }
            preg_match('/^([-+0]*)([0-9]*)(?:\.([0-9]+))?/', $spec, $parts);
            if ($tag === 's' && isset($parts[3])) {
                $text = mb_substr($text, 0, (int)$parts[3], 'UTF-8');
            }
            $padding = str_repeat(' ', max(0, (int)$parts[2] - mb_strlen($text, 'UTF-8')));
            return str_contains($parts[1], '-') ? $text . $padding : $padding . $text;
        }
        if (kind($value) !== 'number') {
            fail('TypeError', 'Numeric format requires a number');
        }
        try {
            return sprintf('%' . ($tag === 'i' ? substr($spec, 0, -1) . 'd' : $spec), $value);
        } catch (\ValueError $error) {
            fail('ValueError', $error->getMessage());
        }
    }, $template);
    if (!$positional && $index !== count($values)) {
        fail('TypeError', 'Extra arguments');
    }
    return scalar_text($result);
}

trait NativeBoundary
{
    public function incoming(mixed $value): mixed
    {
        if (is_string($value)) {
            return scalar_text($value);
        }
        if ($value === null || is_bool($value) || is_int($value) || is_float($value)) {
            return $value;
        }
        if ($value instanceof NativeValue || $value instanceof ArrayValue || $value instanceof ObjectValue || $value instanceof BinaryValue || $value instanceof TypeValue || $value instanceof Instance || $value instanceof ExportFunction) {
            return $value;
        }
        return new NativeValue($value);
    }
    public function outgoing(mixed $value, ?Context $ctx = null, ?\SplObjectStorage $memo = null): mixed
    {
        if ($value instanceof NativeValue) {
            return $value->value;
        }
        if ($value instanceof BinaryValue) {
            return $value->bytes;
        }
        if ($value === null || is_scalar($value)) {
            return $value;
        }
        if ($value instanceof ExportFunction || $value instanceof TypeValue || $value instanceof Instance) {
            return $value;
        }
        $memo ??= new \SplObjectStorage();
        if ($value instanceof ArrayValue) {
            if ($memo->offsetExists($value)) {
                fail('TypeError', 'Cyclic Spoon arrays cannot be copied to native PHP arrays');
            }
            $memo[$value] = true;
            try {
                return array_map(fn (mixed $item): mixed => $this->outgoing($item, $ctx, $memo), $value->items);
            } finally {
                $memo->offsetUnset($value);
            }
        }
        if ($value instanceof ObjectValue) {
            $memo ??= new \SplObjectStorage();
            if ($memo->offsetExists($value)) {
                return $memo[$value];
            }
            $result = new \stdClass();
            $memo[$value] = $result;
            foreach ($value->keys() as $key) {
                if (str_starts_with($key, "\0")) {
                    fail('ValueError', 'PHP object property names cannot start with NUL');
                }
                $result->$key = $this->outgoing($value[$key], $ctx, $memo);
            }
            return $result;
        }
        return null;
    }
    public function normalized(mixed $value, ?\SplObjectStorage $memo = null): mixed
    {
        if ($value instanceof NativeValue) {
            $value = $value->value;
        }
        $memo ??= new \SplObjectStorage();
        if ($value instanceof \stdClass) {
            if ($memo->offsetExists($value)) {
                return $memo[$value];
            } $result = new ObjectValue();
            $memo[$value] = $result;
            foreach ($value as $key => $item) {
                $result[(string)$key] = $this->normalized($item, $memo);
            }
            return $result;
        }
        if (is_array($value)) {
            validate_native_array($value);
            $result = array_is_list($value) ? new ArrayValue() : new ObjectValue();
            foreach ($value as $key => $item) {
                if ($result instanceof ArrayValue) {
                    $result[] = $this->normalized($item, $memo);
                } else {
                    $result[(string)$key] = $this->normalized($item, $memo);
                }
            }
            return $result;
        }
        return $this->incoming($value);
    }
    public function nativeCallable(mixed $value): bool
    {
        try {
            return is_callable($value) || is_string($value) && class_exists($value);
        } catch (\Throwable $error) {
            throw new SpoonError('NativeError', [new NativeValue($error)]);
        }
    }
    public function nativeCall(NativeValue $function, array $args, ObjectValue $kwargs, Context $ctx): mixed
    {
        try {
            $arguments = (function () use ($args, $kwargs, $ctx): \Generator {
                foreach ($args as $value) {
                    yield $this->outgoing($value, $ctx);
                }
                foreach ($kwargs->keys() as $key) {
                    yield $key => $this->outgoing($kwargs[$key], $ctx);
                }
            })();
            $raw = $function->value;
            return $this->incoming(is_string($raw) && class_exists($raw) ? new $raw(...$arguments) : $raw(...$arguments));
        } catch (SpoonError $error) {
            throw $error;
        } catch (\Throwable $error) {
            throw new SpoonError('NativeError', [new NativeValue($error)]);
        }
    }
    public function nativeCallback(mixed $function, Context $ctx, string $mode = 'sync', array $clauses = []): NativeValue
    {
        if (!token_in($mode, ['sync', 'async'])) {
            fail('ValueError', 'Unknown callback mode');
        }
        if ($mode === 'async') {
            fail('UnsupportedOperation', 'PHP supports synchronous native callbacks only');
        }
        if ($function instanceof NativeValue && $this->nativeCallable($function->value)) {
            return $function;
        }
        if (!$this->isCallable($function)) {
            fail('TypeError', 'Expected callback function');
        }
        $cached = ($this->callbackCache[$function][$mode] ?? null)?->get();
        if ($clauses === [] && $cached !== null) {
            return new NativeValue($cached);
        }
        $captured = $ctx->with();
        $callback = function (mixed ...$arguments) use ($function, $captured, $clauses): mixed {
            $local = $captured->with(scope: new NamespaceValue($captured->scope), previous: null, inFunction: true, loopDepth: 0);
            $positional = [];
            $named = new ObjectValue();
            foreach ($arguments as $key => $value) {
                if (is_int($key)) {
                    $positional[] = $this->incoming($value);
                } else {
                    $named[$key] = $this->incoming($value);
                }
            }
            try {
                try {
                    try {
                        $local->previous = $this->call($function, $positional, $named, $local);
                        return $this->outgoing($local->previous, $local);
                    } catch (SpoonError $error) {
                        if (!isset($clauses['catch'])) {
                            throw $error;
                        }
                        return $this->outgoing($this->sequence($clauses['catch'], $local->with(error: $error, previous: $error->value())), $local);
                    }
                } finally {
                    if (isset($clauses['finally'])) {
                        $this->sequence($clauses['finally'], $local);
                    }
                }
            } catch (ReturnSignal $signal) {
                return $this->outgoing($signal->value, $local);
            }
        };
        if ($clauses === []) {
            $entries = $this->callbackCache[$function] ?? [];
            $entries[$mode] = \WeakReference::create($callback);
            $this->callbackCache[$function] = $entries;
        }
        return new NativeValue($callback);
    }
    public function nativeSyntax(string $name, array $arguments, Context $ctx): mixed
    {
        if ($name === 'native_eval') {
            if (count($arguments) !== 1) {
                fail('TypeError', 'native_eval expects one string');
            }
            $source = $this->evaluate($arguments[0], $ctx);
            if (!is_string($source)) {
                fail('TypeError', 'native_eval expects one string');
            }
            try {
                return new NativeValue((static function (): mixed {
                    return eval('namespace { return ' . func_get_arg(0) . '; }');
                })($source));
            } catch (\Throwable $error) {
                throw new SpoonError('NativeError', [new NativeValue($error)]);
            }
        }
        if ($name === 'native_callback') {
            $mode = token_in($arguments[0] ?? null, ['sync', 'async']) ? array_shift($arguments) : 'sync';
            if ($arguments === []) {
                fail('TypeError', 'Missing callback');
            }
            if ($mode === 'async') {
                fail('UnsupportedOperation', 'PHP supports synchronous native callbacks only');
            }
            $function = $this->evaluate(array_shift($arguments), $ctx);
            if (count($arguments) % 2 !== 0) {
                fail('SyntaxError', 'Invalid callback clauses');
            }
            $clauses = [];
            for ($index = 0; $index < count($arguments); $index += 2) {
                $key = $arguments[$index];
                $code = $arguments[$index + 1];
                if (!token_in($key, ['catch', 'finally']) || isset($clauses[$key]) || isset($clauses['finally']) || !$code instanceof ArrayValue) {
                    fail('SyntaxError', 'Invalid callback clause');
                }
                $clauses[$key] = $code;
            }
            return $this->nativeCallback($function, $ctx, $mode, $clauses);
        }
        return $this->host->nativeImport($this, $arguments, $ctx);
    }
    public function nativeMember(NativeValue $value, mixed $key, string $mode, Context $ctx): mixed
    {
        if ($mode === '...') {
            if (!is_string($key) || !isset(method_signatures()['native'][$key])) {
                fail('KeyError', 'Unknown native type member');
            }
            return new MethodFunction('native', $key);
        }
        $raw = $value->value;
        try {
            if ($raw instanceof NativeGlobals) {
                if (!is_string($key)) {
                    fail('TypeError', 'Global name must be string');
                }
                return $this->incoming($raw->read($key));
            }
            if ($mode === '.') {
                if (!is_string($key)) {
                    fail('TypeError', 'Attribute name must be string');
                }
                if (is_object($raw) && is_callable([$raw, $key])) {
                    return new NativeValue(\Closure::fromCallable([$raw, $key]));
                }
                if (is_string($raw) && class_exists($raw)) {
                    if (is_callable([$raw, $key])) {
                        return new NativeValue(\Closure::fromCallable([$raw, $key]));
                    }
                    if (defined($raw . '::' . $key)) {
                        return $this->incoming(constant($raw . '::' . $key));
                    }
                }
                if (is_object($raw) && property_exists($raw, $key)) {
                    return $this->incoming($raw->$key);
                }
                fail('KeyError', 'No public host member: ' . $key);
            }
            $key = $this->outgoing($key, $ctx);
            return $this->incoming($raw[$key]);
        } catch (SpoonError $error) {
            throw $error;
        } catch (\Throwable $error) {
            throw new SpoonError('NativeError', [new NativeValue($error)]);
        }
    }
    public function nativeWrite(NativeValue $value, mixed $key, string $mode, mixed $data): mixed
    {
        if ($mode === '...') {
            fail('TypeError', 'Native type members are read-only');
        }
        try {
            if ($value->value instanceof NativeGlobals) {
                if (!is_string($key)) {
                    fail('TypeError', 'Global name must be string');
                } $value->value->write($key, $this->outgoing($data));
                return $data;
            }
            if ($mode === '.') {
                if (!is_string($key)) {
                    fail('TypeError', 'Attribute name must be string');
                }
                $value->value->$key = $this->outgoing($data);
            } else {
                $value->value[$this->outgoing($key)] = $this->outgoing($data);
            }
            return $data;
        } catch (SpoonError $error) {
            throw $error;
        } catch (\Throwable $error) {
            throw new SpoonError('NativeError', [new NativeValue($error)]);
        }
    }
}

class ExportFunction implements VmCallable
{
    public array $parameters;
    public function __construct(public \Closure $function, mixed $arguments, public array $result = [], public bool $syntax = false)
    {
        $this->parameters = $syntax ? [] : parse_parameters($arguments);
    }
    public function vmCall(Interpreter $vm, array $args, ObjectValue $kwargs, Context $ctx): mixed
    {
        try {
            $api = new NativeInterface($vm, $ctx);
            if ($this->syntax) {
                return $vm->normalized(($this->function)($api, new ArrayValue($args)));
            }
            $values = $vm->argumentValues($this->parameters, $args, $kwargs, $ctx);
            $plans = [];
            foreach ($this->parameters as $parameter) {
                $specs = $vm->resolveSpecs($parameter->types, $ctx, ['any', 'auto', 'const', 'frozen', 'async_function']);
                if (array_any($specs, static fn (TypeSpec $spec): bool => $spec->head === 'async_function')) {
                    fail('UnsupportedOperation', 'PHP supports synchronous native callbacks only');
                }
                [, $changes] = $vm->prepareResolved($specs, $values[$parameter->name], $ctx);
                array_push($plans, ...$changes);
            }
            $vm->commitConstraints($plans);
            $convert = static fn (mixed $value): mixed => $vm->isCallable($value) && !$value instanceof NativeValue ? $vm->nativeCallback($value, $ctx)->value : $vm->outgoing($value, $ctx);
            $remaining = count($args);
            $hasVariadic = array_any($this->parameters, static fn (Parameter $parameter): bool => $parameter->option === '*' && count($values[$parameter->name]) > 0);
            $arguments = (function () use ($api, $values, $convert, $remaining, $hasVariadic): \Generator {
                yield $api;
                foreach ($this->parameters as $parameter) {
                    $value = $values[$parameter->name];
                    if ($parameter->option === '*') {
                        foreach ($value as $item) {
                            yield $convert($item);
                        }
                    } elseif ($parameter->option === '**') {
                        foreach ($value->keys() as $key) {
                            yield $key => $convert($value[$key]);
                        }
                    } elseif ($remaining > 0 || $hasVariadic) {
                        yield $convert($value);
                        $remaining = max(0, $remaining - 1);
                    } else {
                        yield $parameter->name => $convert($value);
                    }
                }
            })();
            $result = $vm->normalized(($this->function)(...$arguments));
            $vm->checkTypes($this->result, $result, $ctx);
            return $result;
        } catch (SpoonError $error) {
            throw $error;
        } catch (\Throwable $error) {
            throw new SpoonError('NativeError', [new NativeValue($error)]);
        }
    }
}
final readonly class NativeReadonly implements \ArrayAccess, \IteratorAggregate, \Countable
{
    private array $entries;
    public function __construct(iterable $items)
    {
        $entries = [];
        foreach ($items as $key => $value) {
            $entries['k' . $key] = $value;
        } $this->entries = $entries;
    }
    public function offsetExists(mixed $offset): bool
    {
        return array_key_exists('k' . $offset, $this->entries);
    }
    public function offsetGet(mixed $offset): mixed
    {
        if (!$this->offsetExists($offset)) {
            fail('KeyError', (string)$offset);
        }
        return $this->entries['k' . $offset];
    }
    public function offsetSet(mixed $offset, mixed $value): never
    {
        fail('TypeError', 'Read-only host value');
    }
    public function offsetUnset(mixed $offset): never
    {
        fail('TypeError', 'Read-only host value');
    }
    public function __get(string $name): mixed
    {
        return $this[$name];
    }
    public function __set(string $name, mixed $value): never
    {
        fail('TypeError', 'Read-only host value');
    }
    public function count(): int
    {
        return count($this->entries);
    }
    public function getIterator(): \Traversable
    {
        foreach ($this->entries as $key => $value) {
            yield substr($key, 1) => $value;
        }
    }
}
function readonly_native(mixed $value): mixed
{
    if (!$value instanceof ArrayValue && !$value instanceof ObjectValue) {
        return $value;
    }
    $items = (static function () use ($value): \Generator {
        foreach ($value as $key => $item) {
            yield $key => readonly_native($item);
        }
    })();
    return new NativeReadonly($items);
}
class NativeInterface
{
    public function call(mixed $callback, mixed ...$arguments): mixed
    {
        if (!is_callable($callback)) {
            fail('TypeError', 'Expected callback function');
        }
        return $callback(...$arguments);
    }

    public string $SpoonError = SpoonError::class;
    public NativeReadonly $environ { get => readonly_native($this->vm->host->environ($this->context)); }
    public function __construct(public Interpreter $vm, public Context $context, public ?NamespaceValue $exports = null)
    {
    }
    public function export_function(string $name, mixed $args, mixed $result = null, mixed $option = null, ?callable $function = null): ExportFunction
    {
        if ($option !== null && $option !== [] && !($option instanceof ObjectValue && count($option) === 0)) {
            fail('ValueError', 'Unknown export options');
        }
        if ($function === null || $this->exports === null) {
            fail('TypeError', 'Invalid function registration');
        }
        $parser = new Parser($result ?? []);
        $returnTypes = $parser->types();
        $parser->finish();
        if (array_any($returnTypes, static fn (TypeSpec $spec): bool => $spec->head === 'auto')) {
            fail('TypeError', 'Return inference is forbidden');
        }
        $export = new ExportFunction(\Closure::fromCallable($function), $args, $returnTypes);
        foreach ($export->parameters as $parameter) {
            if ($parameter->hasDefault) {
                $parameter->default = new Immediate($this->vm->evaluate($parameter->default, $this->context));
            }
        }
        $this->exports->values[$name] = $export;
        return $export;
    }
    public function export_syntax(string $name, mixed $option = null, ?callable $function = null): ExportFunction
    {
        if ($option !== null && $option !== [] && !($option instanceof ObjectValue && count($option) === 0)) {
            fail('ValueError', 'Unknown export options');
        }
        if ($function === null || $this->exports === null) {
            fail('TypeError', 'Invalid syntax registration');
        }
        $export = new ExportFunction(\Closure::fromCallable($function), [], [], true);
        $this->exports->values[$name] = $export;
        return $export;
    }
    public function export_type(string $name, mixed $base, callable $callback): TypeValue
    {
        if ($this->exports === null) {
            fail('TypeError', 'Registration requires setup interface');
        }
        $definition = fn (ObjectValue $members): mixed => $callback($this, $members);
        $type = $this->vm->defineType([$name, new Immediate($this->vm->evaluate($base, $this->context)), $definition], $this->context, true);
        $this->exports->values[$name] = $type;
        return $type;
    }
    public function to_spoon(mixed $value): mixed
    {
        return $this->vm->normalized($value);
    }
    public function to_native(mixed $value): NativeValue
    {
        return new NativeValue($this->vm->outgoing($value, $this->context));
    }
    public function to_binary(mixed $bytes = ''): BinaryValue
    {
        if ($bytes instanceof NativeValue) {
            $bytes = $bytes->value;
        }
        if ($bytes instanceof BinaryValue) {
            return $bytes;
        }
        if (!is_string($bytes)) {
            fail('TypeError', 'Expected host byte string');
        }
        return new BinaryValue($bytes);
    }
    public function to_string(mixed $value = ''): string
    {
        $value = $value instanceof NativeValue ? $value->value : $value;
        if (!is_string($value)) {
            fail('TypeError', 'Expected host string');
        }
        return scalar_text($value);
    }
    public function to_null(mixed $value = null): null
    {
        $value = $value instanceof NativeValue ? $value->value : $value;
        if ($value !== null) {
            fail('TypeError', 'Expected host null');
        }
        return null;
    }
    public function to_boolean(mixed $value = false): bool
    {
        $value = $value instanceof NativeValue ? $value->value : $value;
        if (!is_bool($value)) {
            fail('TypeError', 'Expected host boolean');
        }
        return $value;
    }
    public function to_number(mixed $value = 0): int|float
    {
        $value = $value instanceof NativeValue ? $value->value : $value;
        if (!is_int($value) && !is_float($value)) {
            fail('TypeError', 'Expected host number');
        }
        return $value;
    }
    public function to_array(mixed $value = []): ArrayValue
    {
        $value = $value instanceof NativeValue ? $value->value : $value;
        if ($value instanceof ArrayValue) {
            return $value;
        }
        if (!is_array($value) || !array_is_list($value)) {
            fail('TypeError', 'Expected host list array');
        }
        validate_native_array($value);
        return $this->vm->normalized($value);
    }
    public function to_object(mixed $value = []): ObjectValue
    {
        $value = $value instanceof NativeValue ? $value->value : $value;
        if ($value instanceof ObjectValue) {
            return $value;
        }
        if (!is_array($value) && !$value instanceof \stdClass) {
            fail('TypeError', 'Expected host object or associative array');
        }
        if (is_array($value)) {
            validate_native_array($value);
        }
        $normalized = $this->vm->normalized($value);
        if ($normalized instanceof ObjectValue) {
            return $normalized;
        }
        return new ObjectValue($normalized);
    }
    public function eval(mixed ...$code): mixed
    {
        return $this->vm->sequence(new ArrayValue($code), $this->context->with(scope: new NamespaceValue($this->context->scope)));
    }
    public function run(mixed ...$code): mixed
    {
        return $this->vm->sequence(new ArrayValue($code), $this->context->with());
    }
    public function json_parse(string $text, mixed $options = null): mixed
    {
        return $this->vm->syntaxCall('json_parse', [new Immediate($text), new Immediate($this->to_object($options ?? []))], $this->context);
    }
    public function json_stringify(mixed $value, mixed $options = null): string
    {
        return $this->vm->syntaxCall('json_stringify', [new Immediate($this->to_spoon($value)), new Immediate($this->to_object($options ?? []))], $this->context);
    }
    public function json_serialize(mixed $value, mixed $options = null): string
    {
        return $this->vm->syntaxCall('json_serialize', [new Immediate($this->to_spoon($value)), new Immediate($this->to_object($options ?? []))], $this->context);
    }
}

function import_bindings(array $tokens): array
{
    $result = [];
    if (is_string($tokens[0] ?? null)) {
        $name = array_shift($tokens);
        if ($name === '*') {
            if (count($tokens) !== 2 || $tokens[0] !== '=>' || !$tokens[1] instanceof ArrayValue) {
                fail('SyntaxError', 'Expected * => [destination]');
            }
            parse_target($tokens[1]);
            return [['*', $tokens[1]]];
        }
        if ($name === '=>') {
            fail('SyntaxError', 'Invalid import binding');
        }
        parse_target(new ArrayValue([$name]));
        $result[] = [null, new ArrayValue([$name])];
    }
    if ($tokens !== []) {
        if (count($tokens) !== 1 || !$tokens[0] instanceof ArrayValue) {
            fail('SyntaxError', 'Expected named import list');
        }
        $names = $tokens[0]->items;
        $offset = 0;
        while ($offset < count($names)) {
            $name = $names[$offset++];
            if (!is_string($name) || token_in($name, ['*', '=>'])) {
                fail('SyntaxError', 'Expected export name');
            }
            $destination = new ArrayValue([$name]);
            if (($names[$offset] ?? null) === '=>') {
                $offset++;
                if (!($names[$offset] ?? null) instanceof ArrayValue) {
                    fail('SyntaxError', 'Expected import destination');
                } $destination = $names[$offset++];
            }
            parse_target($destination);
            $result[] = [$name, $destination];
        }
    }
    return $result;
}
function url_join(string $base, string $reference): string
{
    $origin = parse_url($base);
    $parts = parse_url($reference);
    if ($origin === false || $parts === false) {
        fail('ValueError', 'Invalid URL');
    }
    $scheme = $parts['scheme'] ?? $origin['scheme'];
    $authority = $parts['host'] ?? $origin['host'];
    $port = $parts['port'] ?? (isset($parts['host']) ? null : ($origin['port'] ?? null));
    $referencePath = $parts['path'] ?? '';
    if (isset($parts['host'])) {
        $path = $referencePath === '' ? '/' : $referencePath;
    } elseif ($referencePath === '') {
        $path = $origin['path'] ?? '/';
    } elseif ($referencePath[0] === '/') {
        $path = $referencePath;
    } else {
        $basePath = $origin['path'] ?? '/';
        $slash = strrpos($basePath, '/');
        $path = ($slash === false ? '/' : substr($basePath, 0, $slash + 1)) . $referencePath;
    }
    $segments = [];
    foreach (explode('/', $path) as $segment) {
        if ($segment === '.') {
            continue;
        }
        if ($segment === '..') {
            if (count($segments) > 1) {
                array_pop($segments);
            }
        } else {
            $segments[] = $segment;
        }
    }
    $path = implode('/', $segments);
    if (str_ends_with($referencePath, '/.') || str_ends_with($referencePath, '/..')) {
        $path .= '/';
    }
    $query = $parts['query'] ?? ($referencePath === '' && !isset($parts['host']) ? ($origin['query'] ?? null) : null);
    return $scheme . '://' . $authority . ($port !== null ? ':' . $port : '') . $path . ($query !== null ? '?' . $query : '') . (isset($parts['fragment']) ? '#' . $parts['fragment'] : '');
}

function http_form_scalar(mixed $value): string
{
    if ($value instanceof Instance) {
        $value = $value->payload;
    }
    if (is_string($value)) {
        return scalar_text($value);
    }
    if ($value === null) {
        return 'null';
    }
    if (is_bool($value)) {
        return $value ? 'true' : 'false';
    }
    if (!is_int($value) && !is_float($value)) {
        fail('TypeError', 'HTTP form values must be string, number, boolean or null');
    }
    if ($value == 0) {
        return '0';
    }
    if (is_float($value) && !is_finite($value)) {
        return display($value);
    }
    $text = strtolower(is_int($value) ? (string)$value : json_encode($value, JSON_THROW_ON_ERROR));
    $sign = str_starts_with($text, '-') ? '-' : '';
    if ($sign !== '') {
        $text = substr($text, 1);
    }
    [$coefficient, $exponent] = array_pad(explode('e', $text, 2), 2, '0');
    [$first, $rest] = array_pad(explode('.', $coefficient, 2), 2, '');
    $digits = $first . $rest;
    $position = strlen($first) + (int)$exponent;
    $result = $position <= 0 ? '0.' . str_repeat('0', -$position) . $digits : ($position >= strlen($digits) ? $digits . str_repeat('0', $position - strlen($digits)) : substr($digits, 0, $position) . '.' . substr($digits, $position));
    if (str_contains($result, '.')) {
        $result = rtrim(rtrim($result, '0'), '.');
    }
    return $sign . $result;
}
function http_form_encode(ObjectValue $value): string
{
    $component = static fn (string $text): string => str_replace('%20', '+', rawurlencode(scalar_text($text)));
    $pairs = [];
    foreach ($value->keys() as $key) {
        $pairs[] = $component($key) . '=' . $component(http_form_scalar($value[$key]));
    }
    return implode('&', $pairs);
}
class NativeGlobals
{
    public function read(string $name): mixed
    {
        if (array_key_exists($name, $GLOBALS)) {
            return $GLOBALS[$name];
        }
        fail('KeyError', 'Unknown host global: ' . $name);
    }
    public function write(string $name, mixed $value): void
    {
        $GLOBALS[$name] = $value;
    }
}
function text_encode(string $text, string $encoding): string
{
    scalar_text($text);
    if ($encoding === '') {
        fail('ValueError', 'Encoding must not be empty');
    }
    $encoding = strtolower($encoding) === 'utf8' ? 'UTF-8' : $encoding;
    if (str_contains($encoding, '//')) {
        fail('ValueError', 'Lossy encoding modifiers are unsupported');
    }
    $bytes = @iconv('UTF-8', $encoding, $text);
    if ($bytes === false) {
        fail('ValueError', 'Cannot encode text as ' . $encoding);
    }
    return $bytes;
}
function text_decode(string $bytes, string $encoding): string
{
    if ($encoding === '') {
        fail('ValueError', 'Encoding must not be empty');
    }
    $encoding = strtolower($encoding) === 'utf8' ? 'UTF-8' : $encoding;
    if (str_contains($encoding, '//')) {
        fail('ValueError', 'Lossy encoding modifiers are unsupported');
    }
    $text = @iconv($encoding, 'UTF-8', $bytes);
    if ($text === false) {
        fail('ValueError', 'Cannot decode text as ' . $encoding);
    }
    return scalar_text($text);
}
class BinaryCodec
{
    use BinaryMethods;
}
class Stream
{
    protected mixed $raw = null;
    protected string $buffer = '';
    protected int $position = 0;
    protected bool $closed = false;
    protected bool $dirty = false;
    protected bool $canRead = false;
    protected bool $canWrite = false;
    protected bool $binary = false;
    protected string $mode = 'r';
    protected string $encoding = 'UTF-8';
    protected ?string $newline = null;
    protected ?string $path = null;
    protected BinaryCodec $codec;
    public static function validateOptions(ObjectValue $options, ?string $path): array
    {
        $mode = $options->get('mode', $path === null ? 'w+' : 'r');
        if (!is_string($mode)) {
            fail('TypeError', 'mode must be string');
        }
        $binary = str_contains($mode, 'b');
        $basic = str_replace('b', '', $mode);
        if ($basic === '') {
            $basic = $path === null ? 'w+' : 'r';
        }
        if (substr_count($mode, 'b') > 1 || !in_array($basic, ['r', 'w', 'a', 'r+', 'w+', 'a+'], true)) {
            fail('ValueError', 'Invalid mode');
        }
        $encoding = $options->get('encoding', 'UTF-8');
        if (!is_string($encoding)) {
            fail('TypeError', 'encoding must be string');
        }
        $encoding = strtolower($encoding) === 'utf8' ? 'UTF-8' : $encoding;
        if (!$binary || !in_array(strtolower($encoding), ['byte_escape', 'base16', 'base32', 'base64', 'percent_encode'], true)) {
            text_decode('', $encoding);
        }
        $newline = $options->get('newline');
        if (!in_array($newline, [null, "\n", "\r", "\r\n"], true)) {
            fail('ValueError', 'Invalid newline');
        }
        return [$basic, $binary, $encoding, $newline];
    }
    public function __construct(?string $path, ObjectValue $options)
    {
        [$this->mode, $this->binary, $this->encoding, $this->newline] = self::validateOptions($options, $path);
        $this->path = $path;
        $this->codec = new BinaryCodec();
        $this->canRead = $this->mode[0] === 'r' || str_contains($this->mode, '+');
        $this->canWrite = $this->mode[0] !== 'r' || str_contains($this->mode, '+');
        if ($this->binary && $path !== null) {
            $this->raw = @fopen($path, $this->mode . 'b');
            if ($this->raw === false) {
                fail(file_exists($path) ? 'OSError' : 'FileNotFoundError', 'Cannot open: ' . $path);
            }
            if ($this->mode[0] === 'a') {
                fseek($this->raw, 0, SEEK_END);
            }
            return;
        }
        if (!$this->binary && $path !== null) {
            if ($this->mode[0] === 'w') {
                $result = @file_put_contents($path, '');
                if ($result === false) {
                    fail('OSError', 'Cannot open: ' . $path);
                }
            } else {
                if (!file_exists($path) && $this->mode[0] === 'a') {
                    if (@file_put_contents($path, '') === false) {
                        fail('OSError', 'Cannot create: ' . $path);
                    }
                }
                $bytes = @file_get_contents($path);
                if ($bytes === false) {
                    fail(file_exists($path) ? 'OSError' : 'FileNotFoundError', 'Cannot open: ' . $path);
                }
                if (strcasecmp($this->encoding, 'UTF-8') === 0 && str_starts_with($bytes, "\xef\xbb\xbf")) {
                    $bytes = substr($bytes, 3);
                }
                $this->buffer = text_decode($bytes, $this->encoding);
            }
        }
        $this->position = $this->mode[0] === 'a' ? $this->length() : 0;
    }
    protected function length(): int
    {
        return $this->binary ? strlen($this->buffer) : mb_strlen($this->buffer, 'UTF-8');
    }
    protected function part(int $start, ?int $size = null): string
    {
        return $this->binary ? substr($this->buffer, $start, $size) : mb_substr($this->buffer, $start, $size, 'UTF-8');
    }
    protected function check(bool $reading = false, bool $writing = false): void
    {
        if ($this->closed) {
            fail('ValueError', 'Stream is closed');
        }
        if ($reading && !$this->canRead || $writing && !$this->canWrite) {
            fail('UnsupportedOperation', 'Stream mode does not permit this operation');
        }
    }
    public function invoke(string $name, mixed ...$args): mixed
    {
        if ($name === 'is_closed') {
            return $this->closed;
        }
        if ($name === 'close') {
            return $this->close();
        }
        $this->check();
        return match ($name) {
            'is_readable' => $this->canRead, 'is_writable' => $this->canWrite, 'is_seekable' => true,
            'seek' => $this->seek(...$args), 'tell' => $this->tell(), 'read' => $this->read(...$args), 'read_line' => $this->readLine(...$args), 'read_all' => $this->readAll(),
            'write' => $this->write(...$args), 'write_all' => $this->writeAll(...$args), 'truncate' => $this->truncate(...$args), 'flush' => $this->flush(),
            default => fail('KeyError', 'No stream method: ' . $name),
        };
    }
    protected function tell(): int
    {
        return $this->raw !== null ? ftell($this->raw) : $this->position;
    }
    protected function seek(mixed $offset): int
    {
        $offset = integer($offset);
        if ($offset < 0) {
            fail('ValueError', 'Negative offset');
        }
        if ($this->raw !== null) {
            if (fseek($this->raw, $offset) !== 0) {
                fail('OSError', 'Seek failed');
            }
        } else {
            $this->position = $offset;
        }
        return $offset;
    }
    protected function read(mixed $size = -1): mixed
    {
        $this->check(reading: true);
        $size = integer($size);
        if ($size < -1) {
            fail('ValueError', 'Invalid read size');
        }
        if ($this->raw !== null) {
            $data = $size === 0 ? '' : ($size === -1 ? stream_get_contents($this->raw) : fread($this->raw, $size));
            if ($data === false) {
                fail('OSError', 'Read failed');
            }
        } else {
            $data = $this->part(min($this->position, $this->length()), $size === -1 ? null : $size);
            $this->position += $this->binary ? strlen($data) : mb_strlen($data, 'UTF-8');
        }
        return $this->binary ? new BinaryValue($data) : $data;
    }
    protected function readAll(): mixed
    {
        $position = $this->tell();
        try {
            $this->seek(0);
            return $this->read();
        } finally {
            $this->seek($position);
        }
    }
    protected function readLine(mixed $size = -1): string
    {
        $this->check(reading: true);
        $size = integer($size);
        if ($size < -1) {
            fail('ValueError', 'Invalid read size');
        }
        $start = $this->tell();
        $data = '';
        $count = 0;
        try {
            while ($size < 0 || $count < $size) {
                $value = $this->read(1);
                $part = $value instanceof BinaryValue ? $value->bytes : $value;
                if ($part === '') {
                    break;
                }
                $data .= $part;
                $count++;
                if ($this->newline === null) {
                    if ($part === "\n") {
                        break;
                    }
                    if ($part === "\r") {
                        if ($size < 0 || $count < $size) {
                            $position = $this->tell();
                            $next = $this->read(1);
                            $next = $next instanceof BinaryValue ? $next->bytes : $next;
                            if ($next === "\n") {
                                $data .= $next;
                            } else {
                                $this->seek($position);
                            }
                        }
                        break;
                    }
                } elseif (str_ends_with($data, $this->newline)) {
                    break;
                }
            }
            $text = $this->binary ? $this->codec->binaryString(new BinaryValue($data), $this->encoding) : $data;
            return $this->newline === null ? str_replace(["\r\n", "\r"], "\n", $text) : str_replace($this->newline, "\n", $text);
        } catch (SpoonError $error) {
            $this->seek($start);
            throw $error;
        }
    }
    protected function encoded(mixed $data): string
    {
        if ($data instanceof BinaryValue && $this->binary) {
            return $data->bytes;
        }
        if (!is_string($data)) {
            fail('TypeError', 'Expected text or binary for binary streams, text for text streams');
        }
        scalar_text($data);
        $text = $this->newline === null ? $data : str_replace("\n", $this->newline, $data);
        return $this->binary ? $this->codec->binaryConstruct($text, $this->encoding)->bytes : $text;
    }
    protected function write(mixed $data): int
    {
        $this->check(writing: true);
        $data = $this->encoded($data);
        if ($this->raw !== null) {
            if ($this->mode[0] === 'a') {
                fseek($this->raw, 0, SEEK_END);
            }
            return write_bytes($this->raw, $data);
        }
        if ($this->mode[0] === 'a') {
            $this->position = $this->length();
        }
        $size = $this->binary ? strlen($data) : mb_strlen($data, 'UTF-8');
        $this->buffer = $this->part(0, min($this->position, $this->length())) . str_repeat("\0", max(0, $this->position - $this->length())) . $data . $this->part(min($this->position + $size, $this->length()));
        $this->position += $size;
        $this->dirty = true;
        return $size;
    }
    protected function writeAll(mixed $data): int
    {
        $this->check(writing: true);
        if ($this->mode[0] === 'a') {
            fail('UnsupportedOperation', 'Cannot replace an append stream');
        }
        $encoded = $this->encoded($data);
        if ($this->raw !== null) {
            $this->seek(0);
            if (!ftruncate($this->raw, 0)) {
                fail('OSError', 'Truncate failed');
            } $size = write_bytes($this->raw, $encoded);
            $this->seek(0);
            return $size;
        }
        $this->buffer = $encoded;
        $this->position = 0;
        $this->dirty = true;
        return $this->length();
    }
    protected function truncate(mixed $size): int
    {
        $this->check(writing: true);
        if ($this->mode[0] === 'a') {
            fail('UnsupportedOperation', 'Cannot truncate an append stream');
        }
        $size = integer($size);
        if ($size < 0) {
            fail('ValueError', 'Negative size');
        }
        if ($this->raw !== null) {
            $position = $this->tell();
            try {
                fseek($this->raw, 0, SEEK_END);
                $end = $this->tell();
                if ($size <= $end) {
                    if (!ftruncate($this->raw, $size)) {
                        fail('OSError', 'Truncate failed');
                    }
                } else {
                    while ($end < $size) {
                        $chunk = min(65536, $size - $end);
                        write_bytes($this->raw, str_repeat("\0", $chunk));
                        $end += $chunk;
                    }
                }
            } finally {
                $this->seek($position);
            }
        } else {
            $this->buffer = $size > $this->length() ? $this->buffer . str_repeat("\0", $size - $this->length()) : $this->part(0, $size);
            $this->dirty = true;
        }
        return $size;
    }
    protected function flush(): null
    {
        if ($this->raw !== null && $this->canWrite && !fflush($this->raw)) {
            fail('OSError', 'Flush failed');
        }
        return null;
    }
    protected function close(): null
    {
        if ($this->closed) {
            return null;
        }
        if ($this->raw !== null) {
            if (!fclose($this->raw)) {
                fail('OSError', 'Close failed');
            }
        } elseif (!$this->binary && $this->path !== null && $this->canWrite && $this->dirty) {
            $bytes = text_encode($this->buffer, $this->encoding);
            $result = @file_put_contents($this->path, $bytes);
            if ($result === false || $result !== strlen($bytes)) {
                fail('OSError', 'Cannot save text stream');
            }
        }
        $this->closed = true;
        return null;
    }
    public function beginClose(): null
    {
        return null;
    }
}
function write_bytes(mixed $target, string $bytes): int
{
    $offset = 0;
    $size = strlen($bytes);
    while ($offset < $size) {
        $written = fwrite($target, substr($bytes, $offset));
        if ($written === false || $written === 0) {
            fail('OSError', 'Write failed');
        } $offset += $written;
    }
    return $size;
}
class StandardStream extends Stream
{
    private string $pending = '';
    public function __construct(mixed $raw, string $name)
    {
        if (!is_resource($raw)) {
            fail('TypeError', 'Expected host stream resource');
        }
        $this->raw = $raw;
        $this->codec = new BinaryCodec();
        $this->canRead = $name === 'stdin';
        $this->canWrite = !$this->canRead;
    }
    private function seekable(): bool
    {
        return is_resource($this->raw) && (stream_get_meta_data($this->raw)['seekable'] ?? false);
    }
    public function invoke(string $name, mixed ...$args): mixed
    {
        $this->closed = !is_resource($this->raw);
        if ($name === 'is_seekable') {
            $this->check();
            return $this->seekable();
        }
        return parent::invoke($name, ...$args);
    }
    protected function seek(mixed $offset): int
    {
        if (!$this->seekable()) {
            fail('UnsupportedOperation', 'Standard stream is not seekable');
        } $this->pending = '';
        return parent::seek($offset);
    }
    protected function tell(): int
    {
        if (!$this->seekable()) {
            fail('UnsupportedOperation', 'Standard stream is not seekable');
        }
        return ftell($this->raw) - strlen($this->pending);
    }
    private function character(): string
    {
        if ($this->pending !== '') {
            $text = $this->pending;
            $this->pending = '';
            return $text;
        }
        $first = fgetc($this->raw);
        if ($first === false) {
            return '';
        }
        $point = ord($first);
        $width = $point < 128 ? 1 : ($point >= 0xc2 && $point <= 0xdf ? 2 : ($point >= 0xe0 && $point <= 0xef ? 3 : ($point >= 0xf0 && $point <= 0xf4 ? 4 : 1)));
        $text = $first;
        while (strlen($text) < $width && ($next = fgetc($this->raw)) !== false) {
            $text .= $next;
        }
        return scalar_text($text);
    }
    protected function read(mixed $size = -1): string
    {
        $this->check(reading: true);
        $size = integer($size);
        if ($size < -1) {
            fail('ValueError', 'Invalid read size');
        }
        $result = '';
        for ($index = 0; $size < 0 || $index < $size; $index++) {
            $char = $this->character();
            if ($char === '') {
                break;
            } $result .= $char;
        }
        return $result;
    }
    protected function readLine(mixed $size = -1): string
    {
        $this->check(reading: true);
        $size = integer($size);
        if ($size < -1) {
            fail('ValueError', 'Invalid read size');
        }
        $result = '';
        for ($index = 0; $size < 0 || $index < $size; $index++) {
            $char = $this->character();
            if ($char === '') {
                break;
            }
            if ($char === "\n") {
                $result .= "\n";
                break;
            }
            if ($char === "\r") {
                if ($size < 0 || $index + 1 < $size) {
                    $next = $this->character();
                    if ($next !== "\n") {
                        $this->pending = $next;
                    }
                } $result .= "\n";
                break;
            }
            $result .= $char;
        }
        return $result;
    }
    protected function readAll(): string
    {
        return $this->seekable() ? parent::readAll() : $this->read();
    }
    protected function write(mixed $data): int
    {
        $this->check(writing: true);
        if (!is_string($data)) {
            fail('TypeError', 'Expected string');
        } scalar_text($data);
        write_bytes($this->raw, $data);
        return mb_strlen($data, 'UTF-8');
    }
    protected function writeAll(mixed $data): int
    {
        if (!$this->seekable()) {
            fail('UnsupportedOperation', 'Standard stream is not seekable');
        } parent::writeAll($data);
        return mb_strlen($data, 'UTF-8');
    }
    protected function truncate(mixed $size): int
    {
        if (!$this->seekable()) {
            fail('UnsupportedOperation', 'Standard stream is not seekable');
        }
        return parent::truncate($size);
    }
    public function beginClose(): never
    {
        fail('UnsupportedOperation', 'Cannot close a standard stream');
    }
    protected function close(): never
    {
        $this->beginClose();
    }
}

class HostState
{
    public ObjectValue $modules;
    public ObjectValue $moduleNames;
    public array $loading = [];
    public function __construct()
    {
        $this->modules = new ObjectValue();
        $this->moduleNames = new ObjectValue();
    }
}
class Host
{
    public ObjectValue $moduleNames;
    public HostState $state;
    private static array $included = [];
    public function __construct(public Interpreter $vm, ?HostState $state = null)
    {
        $this->state = $state ?? new HostState();
        $this->moduleNames = $this->state->moduleNames;
    }
    public function drain(): null
    {
        return null;
    }
    public function shutdown(): null
    {
        return null;
    }
    public function nativeGlobal(): NativeGlobals
    {
        static $value = null;
        return $value ??= new NativeGlobals();
    }
    public function absoluteSource(string $path): string
    {
        if (preg_match('~^(?:https?://|[A-Za-z]:[\\\\/]|/)~', $path) === 1) {
            return $path;
        }
        return getcwd() . DIRECTORY_SEPARATOR . $path;
    }
    public function origin(Context $ctx): string
    {
        for ($scope = $ctx->scope; $scope !== null; $scope = $scope->parent) {
            if ($scope->location !== null) {
                return $scope->location;
            }
        }
        return getcwd() . DIRECTORY_SEPARATOR . '<command>';
    }
    public function resolve(mixed $name, ObjectValue $options, Context $ctx, bool $http = false): string
    {
        if (!is_string($name)) {
            fail('TypeError', 'Path must be a string');
        }
        $drive = $options->get('drive', '');
        if (!is_string($drive)) {
            fail('TypeError', 'drive must be string');
        }
        if (preg_match('~^https?://~', $name) === 1) {
            if (!$http || $drive !== '') {
                fail('ValueError', 'HTTP URL is not valid for this operation');
            }
            return $name;
        }
        if (str_starts_with($name, 'file:')) {
            $parts = parse_url($name);
            if ($parts === false || !in_array($parts['host'] ?? '', ['', 'localhost'], true)) {
                fail('ValueError', 'Remote file authority is unsupported');
            }
            $name = rawurldecode($parts['path'] ?? '');
            if (PHP_OS_FAMILY === 'Windows' && preg_match('~^/[A-Za-z]:~', $name)) {
                $name = substr($name, 1);
            }
        }
        $origin = $this->origin($ctx);
        if (preg_match('~^([^/\\\\:]+:)~', $name, $match)) {
            $explicit = $match[1];
            if ($drive !== '' && strcasecmp($explicit, $drive) !== 0) {
                fail('ValueError', 'Conflicting drive specifications');
            } $drive = $explicit;
        } else {
            $explicit = '';
        }
        if (preg_match('~^https?://~', $origin) && $drive === '') {
            if (!$http) {
                fail('ValueError', 'Local operation requires a local source or explicit drive');
            }
            return url_join($origin, $name);
        }
        if ($drive !== '') {
            if (PHP_OS_FAMILY !== 'Windows' || preg_match('/^[A-Za-z]:$/', $drive) !== 1) {
                fail('ValueError', 'Unknown drive');
            }
            $rest = $explicit !== '' ? substr($name, strlen($explicit)) : $name;
            if (!str_starts_with($rest, '/') && !str_starts_with($rest, '\\')) {
                $base = dirname($origin);
                $rest = preg_replace('~^[A-Za-z]:~', '', $base) . DIRECTORY_SEPARATOR . $rest;
            }
            return $drive . $rest;
        }
        if (preg_match('~^(?:[A-Za-z]:[\\\\/]|/)~', $name) === 1) {
            return $name;
        }
        return dirname($origin) . DIRECTORY_SEPARATOR . $name;
    }
    public function clauses(array $arguments, int $count): array
    {
        if (count($arguments) < $count) {
            fail('TypeError', 'Missing I/O arguments');
        }
        if ((count($arguments) - $count) % 2 !== 0) {
            fail('SyntaxError', 'Expected clause name and code');
        }
        $clauses = [];
        for ($index = $count; $index < count($arguments); $index += 2) {
            $key = $arguments[$index];
            $code = $arguments[$index + 1];
            if (!token_in($key, ['success', 'failure', 'catch', 'finally']) || isset($clauses[$key]) || !$code instanceof ArrayValue) {
                fail('SyntaxError', 'Invalid I/O clause');
            }
            $clauses[$key] = $code;
        }
        return $clauses;
    }
    public function complete(\Closure $operation, array $clauses, Context $ctx): mixed
    {
        $local = $ctx->with();
        try {
            try {
                try {
                    $value = $operation();
                } catch (\Throwable $error) {
                    if (!$error instanceof SpoonError) {
                        $name = match (true) {
                            $error instanceof \TypeError => 'TypeError', $error instanceof \ValueError => 'ValueError', $error instanceof \DivisionByZeroError => 'ZeroDivisionError', default => null
                        };
                        if ($name === null) {
                            throw $error;
                        } $error = new SpoonError($name, [$error->getMessage()]);
                    }
                    if (!isset($clauses['failure'])) {
                        throw $error;
                    }
                    $info = new ObjectValue(['name' => $error->name, 'payload' => literal(new ArrayValue($error->payload)), 'message' => $error->getMessage()]);
                    $value = $this->vm->sequence($clauses['failure'], $local->with(previous: $info, error: $error));
                    $local->previous = $value;
                    return $value;
                }
                if (isset($clauses['success'])) {
                    $value = $this->vm->sequence($clauses['success'], $local->with(previous: $value));
                }
                $local->previous = $value;
                return $value;
            } catch (SpoonError $error) {
                if (!isset($clauses['catch'])) {
                    throw $error;
                }
                return $this->vm->sequence($clauses['catch'], $local->with(previous: $error->value(), error: $error));
            }
        } finally {
            if (isset($clauses['finally'])) {
                $this->vm->sequence($clauses['finally'], $local->with());
            }
        }
    }
    public function syntax(Interpreter $vm, string $name, array $arguments, Context $ctx): mixed
    {
        if ($name === 'environ') {
            if ($arguments !== []) {
                fail('TypeError', 'environ accepts no arguments');
            }
            return $this->environ($ctx);
        }
        if ($name === 'require' || $name === 'import') {
            return $this->moduleSyntax($vm, $name, $arguments, $ctx);
        }
        $count = $name === 'file_close' ? 1 : ($name === 'file_write' ? 3 : 2);
        $clauses = $this->clauses($arguments, $count);
        $callbackForm = isset($clauses['success']) || isset($clauses['failure']);
        $values = array_map(fn (mixed $value): mixed => $vm->evaluate($value, $ctx), array_slice($arguments, 0, $count));
        $operation = $this->ioOperation($name, $values, $ctx);
        $local = $callbackForm ? $ctx->with(inFunction: false, loopDepth: 0) : $ctx;
        $result = $this->complete($operation, $clauses, $local);
        return $callbackForm ? null : $result;
    }
    public function ioOperation(string $name, array $values, Context $ctx): \Closure
    {
        if ($name === 'file_close') {
            if (!$values[0] instanceof Stream) {
                fail('TypeError', 'file_close expects a stream');
            }
            $values[0]->beginClose();
            return fn (): mixed => $values[0]->invoke('close');
        }
        [$path, $options] = $values;
        if (!$options instanceof ObjectValue) {
            fail('TypeError', 'I/O options must be an object');
        }
        $options = literal($options);
        if ($name === 'file_open') {
            $resolved = $path === null ? null : $this->resolve($path, $options, $ctx);
            Stream::validateOptions($options, $resolved);
            return static fn (): Stream => new Stream($resolved, $options);
        }
        $resolved = $this->resolve($path, $options, $ctx, $name === 'file_request');
        $mode = $options->get('mode', $name === 'file_write' ? 'w' : 'r');
        if (!is_string($mode)) {
            fail('TypeError', 'mode must be string');
        }
        $binary = str_contains($mode, 'b');
        $basic = str_replace('b', '', $mode);
        if ($basic === '') {
            $basic = $name === 'file_write' ? 'w' : 'r';
        }
        if (substr_count($mode, 'b') > 1 || !in_array($basic, ['r', 'w', 'a', 'r+', 'w+', 'a+'], true)) {
            fail('ValueError', 'Invalid file mode');
        } $mode = $basic;
        $encoding = $options->get('encoding', 'UTF-8');
        if (!is_string($encoding)) {
            fail('TypeError', 'encoding must be string');
        }
        text_decode('', $encoding);
        $newline = $options->get('newline');
        if ($newline !== null && !in_array($newline, ["\n", "\r", "\r\n"], true)) {
            fail('ValueError', 'Invalid newline');
        }
        if ($name === 'file_write') {
            $data = $values[2];
            if (!$data instanceof BinaryValue && !is_string($data)) {
                fail('TypeError', 'File data must be string or binary');
            }
            $bytes = $data instanceof BinaryValue ? $data->bytes : text_encode($newline === null ? $data : str_replace("\n", $newline, $data), $encoding);
            return static function () use ($resolved, $bytes, $mode): null {
                $written = @file_put_contents($resolved, $bytes, str_starts_with($mode, 'a') ? FILE_APPEND : 0);
                if ($written === false) {
                    fail('OSError', 'Cannot write file: ' . $resolved);
                }
                if ($written !== strlen($bytes)) {
                    fail('OSError', 'Incomplete file write');
                }
                return null;
            };
        }
        return function () use ($resolved, $binary, $encoding, $newline, $options): mixed {
            if (!preg_match('~^https?://~', $resolved) && !file_exists($resolved)) {
                fail('FileNotFoundError', 'File not found: ' . $resolved);
            }
            $bytes = $this->request($resolved, $options);
            if ($bytes === false) {
                fail('OSError', 'Cannot read: ' . $resolved);
            }
            if ($binary) {
                return new BinaryValue($bytes);
            }
            $text = text_decode($bytes, $encoding);
            return $newline === null ? str_replace(["\r\n", "\r"], "\n", $text) : $text;
        };
    }
    public function request(string $path, ObjectValue $options): string
    {
        if (!preg_match('~^https?://~', $path)) {
            $bytes = @file_get_contents($path);
            if ($bytes === false) {
                fail(file_exists($path) ? 'OSError' : 'FileNotFoundError', 'Cannot read: ' . $path);
            }
            return $bytes;
        }
        $headers = $options->get('headers', new ObjectValue());
        if (!$headers instanceof ObjectValue) {
            fail('TypeError', 'headers must be object');
        } $headers = clone $headers;
        if ($options->get('reload', false)) {
            $headers['Cache-Control'] = 'no-cache';
            $headers['Pragma'] = 'no-cache';
        }
        if ($options->has('username')) {
            $headers['Authorization'] = 'Basic ' . base64_encode(http_form_scalar($options['username']) . ':' . http_form_scalar($options->get('password', '')));
        }
        if ($options->has('contentType')) {
            $headers['Content-Type'] = $options['contentType'];
        }
        $data = $options->get('data');
        if ($data instanceof ObjectValue) {
            $data = http_form_encode($data);
            if (!array_any($headers->keys(), static fn (string $key): bool => strtolower($key) === 'content-type')) {
                $headers['Content-Type'] = 'application/x-www-form-urlencoded';
            }
        } elseif ($data instanceof BinaryValue) {
            $data = $data->bytes;
        } elseif ($data !== null && !is_string($data)) {
            fail('TypeError', 'HTTP data must be string, binary or object');
        }
        $method = $options->get('method', $data === null ? 'GET' : 'POST');
        if (!in_array($method, ['GET', 'POST'], true)) {
            fail('ValueError', 'Supported HTTP methods: GET, POST');
        }
        if ($method === 'GET' && $data !== null) {
            scalar_text($data);
            $hash = strpos($path, '#');
            $fragment = $hash === false ? '' : substr($path, $hash);
            if ($hash !== false) {
                $path = substr($path, 0, $hash);
            }
            $path .= (str_contains($path, '?') ? '&' : '?') . $data . $fragment;
            $data = null;
        }
        $timeout = $options->get('timeout', 30000);
        if (kind($timeout) !== 'number' || !is_finite($timeout) || $timeout <= 0) {
            fail('ValueError', 'timeout must be positive milliseconds');
        }
        if ($data !== null && !array_any($headers->keys(), static fn (string $key): bool => strtolower($key) === 'content-type')) {
            $headers['Content-Type'] = 'application/x-www-form-urlencoded';
        }
        for ($redirect = 0; $redirect < 10; $redirect++) {
            $lines = [];
            foreach ($headers->keys() as $key) {
                $value = $headers[$key];
                if (!is_string($value)) {
                    fail('TypeError', 'Header values must be strings');
                }
                if (strpbrk($key . $value, "\r\n") !== false) {
                    fail('ValueError', 'Invalid HTTP header');
                }
                $lines[] = $key . ': ' . $value;
            }
            $context = stream_context_create(['http' => ['method' => $method, 'header' => implode("\r\n", $lines), 'content' => $data ?? '', 'timeout' => $timeout / 1000, 'ignore_errors' => true, 'follow_location' => 0]]);
            $bytes = @file_get_contents($path, false, $context);
            if ($bytes === false) {
                fail('OSError', 'HTTP request failed: ' . $path);
            }
            $status = 0;
            $location = null;
            foreach ($http_response_header ?? [] as $line) {
                if (preg_match('~^HTTP/\S+ ([0-9]{3})~', $line, $match)) {
                    $status = (int)$match[1];
                } elseif (stripos($line, 'Location:') === 0) {
                    $location = trim(substr($line, 9));
                }
            }
            if ($status >= 300 && $status < 400 && $location !== null) {
                $next = url_join($path, $location);
                if (!preg_match('~^https?://~', $next)) {
                    fail('ValueError', 'Unsupported redirect URL');
                }
                $origin = static function (string $url): array {
                    $parts = parse_url($url);
                    return [strtolower($parts['scheme']), strtolower($parts['host']), $parts['port'] ?? ($parts['scheme'] === 'https' ? 443 : 80)];
                };
                if ($origin($path) !== $origin($next)) {
                    foreach ($headers->keys() as $key) {
                        if (strtolower($key) === 'authorization') {
                            unset($headers[$key]);
                        }
                    }
                }
                if ($status === 303 || ($status === 301 || $status === 302) && $method === 'POST') {
                    $method = 'GET';
                    $data = null;
                }
                $path = $next;
                continue;
            }
            if ($status < 200 || $status >= 300) {
                fail('HTTPError', 'HTTP status ' . $status);
            }
            return $bytes;
        }
        fail('HTTPError', 'Too many redirects');
    }
    public function canonicalPath(string $path): string
    {
        $resolved = realpath($path);
        if ($resolved !== false) {
            return $resolved;
        }
        $parent = realpath(dirname($path));
        return $parent !== false ? $parent . DIRECTORY_SEPARATOR . basename($path) : $this->absoluteSource($path);
    }
    public function requireSource(Interpreter $vm, mixed $name, ObjectValue $options, Context $ctx): NamespaceValue
    {
        $path = $this->resolve($name, $options, $ctx, true);
        if (!preg_match('~^https?://~', $path)) {
            $path = $this->canonicalPath($path);
        }
        $key = PHP_OS_FAMILY === 'Windows' && !preg_match('~^https?://~', $path) ? strtolower($path) : $path;
        if (isset($this->state->loading[$key])) {
            fail('ImportError', 'Circular require: ' . $path);
        }
        $reload = $options->get('reload', false);
        if (!is_bool($reload)) {
            fail('TypeError', 'reload must be boolean');
        }
        if ($this->state->modules->has($key) && !$reload) {
            $this->moduleNames[$name] = $this->state->modules[$key];
            return $this->state->modules[$key];
        }
        $this->state->loading[$key] = true;
        try {
            $module = new Interpreter(stdin: $vm->stdin, stdout: $vm->stdout, stderr: $vm->stderr, prompt: $vm->prompt, confirm: $vm->confirm, alert: $vm->alert);
            $module->host = new Host($module, $this->state);
            $module->module_name = $name;
            $module->initializations = $vm->initializations;
            $module->jsonActive = $vm->jsonActive;
            foreach ($vm->types->keys() as $typeName) {
                $type = $vm->types[$typeName];
                if ($type->builtin && $type->base === null) {
                    $module->types[$typeName] = $type;
                    $module->context->scope->values[$typeName] = $type;
                }
            }
            $module->context->scope->builtinValues = clone $module->context->scope->values;
            $compile = $options->get('compile', false);
            if (!is_bool($compile)) {
                fail('TypeError', 'compile must be boolean');
            } $module->compile_default = $compile;
            $operation = $this->ioOperation('file_request', [$path, $options], $ctx);
            $source = $operation();
            if (!is_string($source)) {
                fail('TypeError', 'Spoon source must be text');
            }
            $module->exec($source, $path);
            $namespace = $module->context->scope;
            $namespace->interpreter = $module;
            $this->state->modules[$key] = $namespace;
            $this->moduleNames[$name] = $namespace;
            return $namespace;
        } finally {
            unset($this->state->loading[$key]);
        }
    }
    public function importModule(Interpreter $vm, mixed $name, Context $ctx): NamespaceValue
    {
        if (!is_string($name)) {
            fail('TypeError', 'Module name must be string');
        }
        if (preg_match('/^[_\p{ID_Start}][_\p{ID_Continue}]*$/uD', $name) === 1) {
            $folder = __DIR__ . DIRECTORY_SEPARATOR . 'modules' . DIRECTORY_SEPARATOR;
            if (is_file($folder . $name . '.spoon')) {
                return $this->requireSource($vm, $folder . $name . '.spoon', new ObjectValue(), $ctx);
            }
            foreach ([$folder . $name . '.php', $folder . $name . DIRECTORY_SEPARATOR . 'index.php'] as $candidate) {
                if (is_file($candidate)) {
                    return $this->loadNative($vm, $candidate, $ctx, true);
                }
            }
        }
        return $this->requireSource($vm, $name, new ObjectValue(), $ctx);
    }
    public function moduleSyntax(Interpreter $vm, string $name, array $args, Context $ctx): mixed
    {
        if ($name === 'require') {
            if (count($args) < 1 || count($args) > 2) {
                fail('TypeError', 'require expects path and optional options');
            }
            $values = array_map(fn (mixed $value): mixed => $vm->evaluate($value, $ctx), $args);
            $options = $values[1] ?? new ObjectValue();
            if (!$options instanceof ObjectValue) {
                fail('TypeError', 'I/O options must be an object');
            }
            return $this->requireSource($vm, $values[0], $options, $ctx);
        }
        if ($args === []) {
            fail('TypeError', 'import expects a module path');
        }
        $bindings = import_bindings(array_slice($args, 1));
        $namespace = $this->importModule($vm, $vm->evaluate($args[0], $ctx), $ctx);
        $assignments = [];
        foreach ($bindings as [$source, $destination]) {
            $key = $source ?? '$default';
            if ($key === '*') {
                $value = $namespace;
            } else {
                if (!$namespace->values->has($key) || $namespace->builtinValues?->has($key) && $namespace->values[$key] === $namespace->builtinValues[$key]) {
                    fail('KeyError', 'No module export: ' . $key);
                }
                $value = $namespace->values[$key];
            }
            $assignments[] = [$destination, $value];
        }
        foreach ($assignments as [$destination, $value]) {
            $vm->write($vm->reference(parse_target($destination), $ctx, true), $value, $ctx);
        }
        return $namespace;
    }
    public function loadNative(Interpreter $vm, mixed $name, Context $ctx, bool $spoonOnly = false): mixed
    {
        if (!is_string($name)) {
            fail('TypeError', 'Module name must be string');
        }
        $path = preg_match('~^(?:[./\\\\]|[A-Za-z]:)~', $name) ? $this->resolve($name, new ObjectValue(), $ctx) : stream_resolve_include_path($name);
        if (!$path || !is_file($path)) {
            fail('ImportError', 'Native module not found: ' . $name);
        }
        $path = $this->canonicalPath($path);
        $key = PHP_OS_FAMILY === 'Windows' ? strtolower($path) : $path;
        try {
            if (!array_key_exists($key, self::$included)) {
                self::$included[$key] = (static function (string $file): mixed {
                    return require $file;
                })($path);
            }
            $implementation = self::$included[$key];
            $setup = is_object($implementation) && is_callable([$implementation, 'spoon_setup']);
            if ($spoonOnly && !$setup) {
                fail('ImportError', 'Spoon native module requires spoon_setup: ' . $name);
            }
            if (!$setup) {
                return new NativeValue($implementation);
            }
            if ($vm->nativeModules->has($key)) {
                return $vm->nativeModules[$key];
            }
            if (isset($vm->nativeLoading[$key])) {
                fail('ImportError', 'Circular native setup: ' . $name);
            } $vm->nativeLoading[$key] = true;
            try {
                $exports = new NamespaceValue();
                $implementation->spoon_setup(new NativeInterface($vm, $ctx->with(scope: $exports), $exports));
                $vm->nativeModules[$key] = $exports;
                return $exports;
            } finally {
                unset($vm->nativeLoading[$key]);
            }
        } catch (SpoonError $error) {
            throw $error;
        } catch (\Throwable $error) {
            throw new SpoonError('NativeError', [new NativeValue($error)]);
        }
    }
    public function nativeSymbol(string $name): mixed
    {
        try {
            $class = class_exists($name);
        } catch (\Throwable $error) {
            throw new SpoonError('NativeError', [new NativeValue($error)]);
        }
        $matches = (int)function_exists($name) + (int)defined($name) + (int)$class;
        if ($matches > 1) {
            fail('ImportError', 'Ambiguous native symbol; select its kind with native_eval: ' . $name);
        }
        if (function_exists($name)) {
            return new NativeValue(\Closure::fromCallable($name));
        }
        if (defined($name)) {
            return $this->vm->incoming(constant($name));
        }
        if ($class) {
            return new NativeValue($name);
        }
        fail('KeyError', 'No native symbol: ' . $name);
    }
    public function nativeImport(Interpreter $vm, array $args, Context $ctx): mixed
    {
        if ($args === []) {
            fail('TypeError', 'native_import expects module');
        }
        $name = $vm->evaluate($args[0], $ctx);
        $bindings = import_bindings(array_slice($args, 1));
        $module = $this->loadNative($vm, $name, $ctx);
        $assignments = [];
        foreach ($bindings as [$source, $destination]) {
            if ($module instanceof NamespaceValue) {
                $key = $source ?? '$default';
                if ($key === '*') {
                    $value = $module;
                } else {
                    if (!$module->values->has($key)) {
                        fail('KeyError', $key);
                    } $value = $module->values[$key];
                }
            } else {
                if ($source === null || $source === '*') {
                    fail('UnsupportedOperation', 'PHP native files have no module namespace; specify native symbol names');
                }
                $value = $this->nativeSymbol($source);
            }
            $assignments[] = [$destination, $value];
        }
        foreach ($assignments as [$destination, $value]) {
            $vm->write($vm->reference(parse_target($destination), $ctx, true), $value, $ctx);
        }
        return $module instanceof NamespaceValue ? $module : null;
    }
    public function environ(Context $ctx): ObjectValue
    {
        $origin = $this->origin($ctx);
        $drive = '';
        $protocol = 'file:';
        $hostname = '';
        $port = '';
        $authority = '';
        $locationOrigin = null;
        $search = '';
        $fragment = '';
        if (preg_match('~^https?://~', $origin)) {
            $url = parse_url($origin);
            $protocol = $url['scheme'] . ':';
            $hostname = $url['host'];
            $port = isset($url['port']) ? (string)$url['port'] : '';
            $authority = $hostname . ($port !== '' ? ':' . $port : '');
            $locationOrigin = $protocol . '//' . $authority;
            $path = $url['path'] ?? '/';
            $href = $origin;
            $search = isset($url['query']) ? '?' . $url['query'] : '';
            $fragment = isset($url['fragment']) ? '#' . $url['fragment'] : '';
        } else {
            $path = str_replace('\\', '/', $origin);
            if (preg_match('/^[A-Za-z]:/', $path, $match)) {
                $drive = $match[0];
                $path = substr($path, 2);
            } $href = 'file://' . $path;
        }
        $language = \Locale::getDefault() ?: 'en';
        return new ObjectValue([
            'version' => VERSION, 'system' => 'PHP', 'platform' => PHP_OS_FAMILY, 'platform_version' => php_uname('r'),
            'user_agent' => null, 'language' => $language, 'languages' => new ArrayValue([$language]),
            'location' => new ObjectValue(['protocol' => $protocol, 'hostname' => $hostname, 'port' => $port, 'origin' => $locationOrigin, 'host' => $authority, 'pathname' => $path, 'href' => $href, 'search' => $search, 'hash' => $fragment, 'name' => basename($path), 'path' => dirname($path) . '/', 'drive' => $drive]),
        ]);
    }
}

class InitializationFrame
{
    public bool $done = false;
    public function __construct(public string $kind, public TypeValue $type)
    {
    }
}
class InitializationHook implements VmCallable
{
    public function __construct(public TypeValue $owner, public bool $type = false, public mixed $implementation = null)
    {
    }
    public function vmCall(Interpreter $vm, array $args, ObjectValue $kwargs, Context $ctx): mixed
    {
        $target = $args[0] ?? null;
        $frame = is_object($target) ? ($vm->initializations[$target] ?? null) : null;
        $valid = false;
        if ($frame !== null) {
            for ($current = $frame->type->root(); $current !== null; $current = $current->base) {
                $valid = $valid || $current === $this->owner;
            }
        }
        if ($frame === null || !$valid || $frame->done || $frame->kind !== ($this->type ? 'type' : 'instance') || $this->type && (count($args) !== 1 || count($kwargs) !== 0)) {
            fail('TypeError', 'Invalid or repeated initialization');
        }
        if ($this->implementation !== null) {
            $vm->call($this->implementation, $args, $kwargs, $ctx);
        } elseif (!$this->type) {
            if (count($kwargs) !== 0) {
                fail('TypeError', 'init requires positional arguments');
            }
            $value = $vm->builtinConstruct($this->owner, array_slice($args, 1), $ctx);
            if ($target instanceof Instance) {
                $target->payload = $value;
            } elseif ($target instanceof ArrayValue || $target instanceof ObjectValue) {
                if ($target instanceof ArrayValue) {
                    $target->items = $value->items;
                } else {
                    $target->replace($value);
                }
                $target->constraint = $value->constraint;
                $target->locked = $value->locked;
            } else {
                $target->values = $value->values;
                $target->constraints = $value->constraints;
                $target->locked = $value->locked;
            }
        }
        $frame->done = true;
        return $target;
    }
}
function byte_decode(string $text): string
{
    $output = '';
    $length = strlen($text);
    $escapes = ['n' => "\n", 'r' => "\r", 't' => "\t", 'b' => "\x08", 'f' => "\x0c", '\\' => '\\', '"' => '"', '/' => '/', "'" => "'", 'v' => "\x0b", '0' => "\0"];
    for ($offset = 0; $offset < $length; $offset++) {
        $char = $text[$offset];
        if ($char !== '\\') {
            $output .= $char;
            continue;
        }
        if (++$offset === $length) {
            fail('ValueError', 'Incomplete escape');
        }
        $tag = $text[$offset];
        if (isset($escapes[$tag])) {
            $output .= $escapes[$tag];
            continue;
        }
        if ($tag !== 'x' && $tag !== 'u') {
            fail('ValueError', 'Unknown escape');
        }
        $size = $tag === 'x' ? 2 : 4;
        $digits = substr($text, $offset + 1, $size);
        if (strlen($digits) !== $size || !ctype_xdigit($digits)) {
            fail('ValueError', 'Invalid escape');
        }
        $offset += $size;
        $point = hexdec($digits);
        if ($tag === 'x') {
            $output .= chr($point);
            continue;
        }
        if ($point >= 0xd800 && $point <= 0xdbff) {
            $tail = substr($text, $offset + 1, 6);
            if (preg_match('/^\\\\u[0-9a-fA-F]{4}$/D', $tail) !== 1 || ($low = hexdec(substr($tail, 2))) < 0xdc00 || $low > 0xdfff) {
                fail('ValueError', 'Unpaired surrogate');
            }
            $point = 0x10000 + (($point - 0xd800) << 10) + $low - 0xdc00;
            $offset += 6;
        } elseif ($point >= 0xdc00 && $point <= 0xdfff) {
            fail('ValueError', 'Unpaired surrogate');
        }
        $output .= mb_chr($point, 'UTF-8');
    }
    return $output;
}
function byte_encode(string $bytes): string
{
    $result = '';
    $length = strlen($bytes);
    for ($offset = 0; $offset < $length;) {
        $first = ord($bytes[$offset]);
        $width = $first < 0x80 ? 1 : ($first >= 0xc2 && $first <= 0xdf ? 2 : ($first >= 0xe0 && $first <= 0xef ? 3 : ($first >= 0xf0 && $first <= 0xf4 ? 4 : 0)));
        $text = $width > 0 ? substr($bytes, $offset, $width) : '';
        if ($width > 0 && strlen($text) === $width && preg_match('//u', $text) === 1) {
            $result .= $text === '\\' ? '\\\\' : $text;
            $offset += $width;
        } else {
            $result .= sprintf('\\x%02x', $first);
            $offset++;
        }
    }
    return $result;
}
function base32_encode(string $bytes): string
{
    $alphabet = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';
    $bits = 0;
    $accumulator = 0;
    $output = '';
    foreach (str_split($bytes) as $byte) {
        $accumulator = ($accumulator << 8) | ord($byte);
        $bits += 8;
        while ($bits >= 5) {
            $bits -= 5;
            $output .= $alphabet[($accumulator >> $bits) & 31];
        }
        $accumulator &= (1 << $bits) - 1;
    }
    if ($bits > 0) {
        $output .= $alphabet[($accumulator << (5 - $bits)) & 31];
    }
    return str_pad($output, (int)ceil(strlen($output) / 8) * 8, '=');
}
function base32_decode(string $text): string
{
    if (strlen($text) % 8 !== 0 || preg_match('/^[A-Z2-7]*={0,6}$/D', $text) !== 1) {
        fail('ValueError', 'Invalid base32');
    }
    $bits = 0;
    $accumulator = 0;
    $output = '';
    $alphabet = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';
    foreach (str_split(rtrim($text, '=')) as $char) {
        $accumulator = ($accumulator << 5) | strpos($alphabet, $char);
        $bits += 5;
        if ($bits >= 8) {
            $bits -= 8;
            $output .= chr(($accumulator >> $bits) & 255);
        }
        $accumulator &= (1 << $bits) - 1;
    }
    if (base32_encode($output) !== $text) {
        fail('ValueError', 'Nonzero or invalid base32 padding');
    }
    return $output;
}
function byte_options(array $options, bool $widths): array
{
    $signed = false;
    $order = 'little';
    $width = null;
    $seenOrder = false;
    foreach ($options as $option) {
        if ($option === 'signed') {
            if ($signed) {
                fail('ValueError', 'Duplicate signed option');
            } $signed = true;
            continue;
        }
        if (preg_match('/^(big|little)(16|32|64)?$/D', $option, $match) !== 1 || isset($match[2]) && !$widths || $seenOrder) {
            fail('ValueError', 'Invalid byte order option');
        }
        $order = $match[1];
        $width = isset($match[2]) ? intdiv((int)$match[2], 8) : null;
        $seenOrder = true;
    }
    return [$signed, $order, $width];
}
trait BinaryMethods
{
    public function binaryConstruct(mixed $value, mixed ...$options): BinaryValue
    {
        foreach ($options as $option) {
            if (!is_string($option)) {
                fail('TypeError', 'Binary options must be strings');
            }
        }
        $options = array_map(strtolower(...), $options);
        if ($value instanceof BinaryValue) {
            if ($options !== []) {
                fail('TypeError', 'No options for binary copy');
            }
            return new BinaryValue($value->bytes);
        }
        if (is_string($value)) {
            if (count($options) > 1) {
                fail('TypeError', 'Expected one encoding');
            }
            $mode = $options[0] ?? 'byte_escape';
            if ($mode === 'byte_escape') {
                return new BinaryValue(byte_decode($value));
            }
            if ($mode === 'base16') {
                if (preg_match('/^(?:[0-9a-fA-F]{2})*$/D', $value) !== 1) {
                    fail('ValueError', 'Invalid base16');
                }
                return new BinaryValue(hex2bin($value));
            }
            if ($mode === 'base32') {
                return new BinaryValue(base32_decode($value));
            }
            if ($mode === 'base64') {
                $data = base64_decode($value, true);
                if ($data === false || base64_encode($data) !== $value) {
                    fail('ValueError', 'Nonzero or invalid base64 padding');
                }
                return new BinaryValue($data);
            }
            if ($mode === 'percent_encode') {
                if (preg_match('/[^\x00-\x7f]|%(?![0-9a-fA-F]{2})/', $value) === 1) {
                    fail('ValueError', 'Invalid percent input');
                }
                return new BinaryValue(rawurldecode($value));
            }
            return new BinaryValue(text_encode($value, $mode));
        }
        $number = integer($value);
        [$signed, $order, $width] = byte_options($options, true);
        if ($number < 0 && !$signed) {
            fail('ValueError', 'Negative value requires signed');
        }
        $bytes = '';
        $remaining = $number;
        do {
            $byte = $remaining & 255;
            $bytes .= chr($byte);
            $remaining >>= 8;
            $fits = $remaining === 0 && (!$signed || $byte < 128) || $remaining === -1 && $signed && $byte >= 128;
        } while ($width === null ? !$fits : strlen($bytes) < $width);
        if (!$fits) {
            fail('OverflowError', 'Integer does not fit');
        }
        return new BinaryValue($order === 'big' ? strrev($bytes) : $bytes);
    }
    public function binaryNumber(BinaryValue $value, mixed ...$options): int|float
    {
        if (strlen($value->bytes) > 8) {
            fail('ValueError', 'At most eight bytes can be converted to number');
        }
        foreach ($options as $option) {
            if (!is_string($option)) {
                fail('TypeError', 'Options must be strings');
            }
        }
        [$signed, $order] = byte_options(array_map(strtolower(...), $options), false);
        $bytes = $order === 'little' ? strrev($value->bytes) : $value->bytes;
        $number = $signed && $bytes !== '' && ord($bytes[0]) >= 128 ? -1 : 0;
        foreach (str_split($bytes) as $byte) {
            $number = $number * 256 + ord($byte);
        }
        return $number;
    }
    public function binaryString(BinaryValue $value, mixed $mode = 'byte_escape'): string
    {
        if (!is_string($mode)) {
            fail('TypeError', 'Encoding must be string');
        }
        $mode = strtolower($mode);
        if ($mode === 'byte_escape') {
            return byte_encode($value->bytes);
        }
        if ($mode === 'base16') {
            return bin2hex($value->bytes);
        }
        if ($mode === 'base32') {
            return base32_encode($value->bytes);
        }
        if ($mode === 'base64') {
            return base64_encode($value->bytes);
        }
        if ($mode === 'percent_encode') {
            return rawurlencode($value->bytes);
        }
        return text_decode($value->bytes, $mode);
    }
}

trait TextMethods
{
    public function textEncoding(string $text, mixed $mode = 'unicode_escape', bool $decode = false): string
    {
        if (!is_string($mode)) {
            fail('TypeError', 'Encoding must be string');
        }
        $mode = strtolower($mode);
        if ($mode === 'unicode_escape') {
            try {
                if ($decode) {
                    return scalar_text(json_decode('"' . $text . '"', flags: JSON_THROW_ON_ERROR));
                }
                return str_replace("\x7f", '\\u007f', substr(json_encode($text, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR), 1, -1));
            } catch (\JsonException $error) {
                fail('ValueError', $error->getMessage());
            }
        }
        if ($mode === 'percent_encode') {
            return $decode ? $this->binaryString($this->binaryConstruct($text, 'percent_encode'), 'utf-8') : rawurlencode($text);
        }
        if ($mode === 'html_escape') {
            if (!$decode) {
                $result = '';
                foreach (mb_str_split($text, 1, 'UTF-8') as $char) {
                    $point = mb_ord($char, 'UTF-8');
                    $result .= $point > 127 || str_contains("&<>\"'", $char) ? sprintf('&#x%X;', $point) : $char;
                }
                return $result;
            }
            return html_unescape($text);
        }
        fail('ValueError', 'Unknown string encoding');
    }
    public function formatTemplate(string $template, Context $ctx): string
    {
        $result = '';
        $offset = 0;
        $length = strlen($template);
        $pairs = ['{' => '}', '[' => ']', '(' => ')'];
        while ($offset < $length) {
            if (token_in(substr($template, $offset, 2), ['{{', '}}'])) {
                $result .= $template[$offset];
                $offset += 2;
                continue;
            }
            if ($template[$offset] === '}') {
                fail('SyntaxError', 'Unmatched } in template');
            }
            if ($template[$offset] !== '{') {
                $result .= $template[$offset++];
                continue;
            }
            $start = $offset++;
            $stack = ['}'];
            $quote = null;
            while ($offset < $length && $stack !== []) {
                $char = $template[$offset];
                if ($quote !== null) {
                    if ($char === '\\') {
                        $offset += 2;
                        continue;
                    }
                    if ($char === $quote) {
                        $quote = null;
                    }
                } elseif ($char === '"' || $char === "'") {
                    $quote = $char;
                } elseif (substr($template, $offset, 2) === '//') {
                    $offset = strpos($template, "\n", $offset + 2);
                    if ($offset === false) {
                        $offset = $length;
                    }
                    continue;
                } elseif (substr($template, $offset, 2) === '/*') {
                    $end = strpos($template, '*/', $offset + 2);
                    if ($end === false) {
                        fail('SyntaxError', 'Unterminated template comment');
                    } $offset = $end + 2;
                    continue;
                } elseif (isset($pairs[$char])) {
                    $stack[] = $pairs[$char];
                } elseif (str_contains('})]', $char) && array_pop($stack) !== $char) {
                    fail('SyntaxError', 'Mismatched template delimiters');
                }
                $offset++;
            }
            if ($stack !== []) {
                fail('SyntaxError', 'Unclosed template expression');
            }
            $result .= display($this->evaluate(loads(substr($template, $start, $offset - $start)), $ctx));
        }
        return $result;
    }
    public function textMethod(mixed $value, string $name, array $options, Context $ctx): mixed
    {
        $binary = $value instanceof BinaryValue;
        $raw = $binary ? $value->bytes : $value;
        $encoding = $binary ? '8bit' : 'UTF-8';
        $length = mb_strlen($raw, $encoding);
        $wrap = static fn (string $text): mixed => $binary ? new BinaryValue($text) : scalar_text($text);
        if ($name === 'lower' || $name === 'upper') {
            return $wrap($binary ? ($name === 'lower' ? strtolower($raw) : strtoupper($raw)) : ($name === 'lower' ? mb_strtolower($raw, 'UTF-8') : mb_strtoupper($raw, 'UTF-8')));
        }
        if ($name === 'normalize') {
            $forms = ['NFC' => \Normalizer::FORM_C, 'NFD' => \Normalizer::FORM_D, 'NFKC' => \Normalizer::FORM_KC, 'NFKD' => \Normalizer::FORM_KD];
            if (!is_string($options[0])) {
                fail('TypeError', 'Normalization form must be string');
            }
            if (!isset($forms[$options[0]])) {
                fail('ValueError', 'Invalid normalization form');
            }
            $result = \Normalizer::normalize($raw, $forms[$options[0]]);
            if ($result === false) {
                fail('ValueError', 'Normalization failed');
            }
            return $result;
        }
        if (token_in($name, ['index', 'index_last', 'find', 'count', 'starts_with', 'ends_with', 'remove_prefix', 'remove_suffix'])) {
            $test = $this->sameSequence($value, $options[0]);
            $size = mb_strlen($test, $encoding);
            if ($name === 'count') {
                return $test === '' ? $length + 1 : substr_count($raw, $test);
            }
            if ($name === 'remove_prefix') {
                return $wrap(str_starts_with($raw, $test) ? substr($raw, strlen($test)) : $raw);
            }
            if ($name === 'remove_suffix') {
                return $wrap($test !== '' && str_ends_with($raw, $test) ? substr($raw, 0, -strlen($test)) : $raw);
            }
            $offset = $name === 'starts_with' ? min(max(integer($options[1]), 0), $length) : (($options[1] ?? null) === null ? $length : min(max(integer($options[1]), 0), $length));
            if ($name === 'starts_with') {
                return str_starts_with(mb_substr($raw, $offset, null, $encoding), $test);
            }
            if ($name === 'ends_with') {
                return str_ends_with(mb_substr($raw, 0, $offset, $encoding), $test);
            }
            $found = $name === 'index_last' ? mb_strrpos(mb_substr($raw, 0, $offset + $size, $encoding), $test, 0, $encoding) : mb_strpos($raw, $test, $offset, $encoding);
            return $name === 'find' ? $found !== false : ($found === false ? -1 : $found);
        }
        if (token_in($name, ['trim', 'trim_start', 'trim_end'])) {
            $space = "\u{0009}\u{000b}\u{000c}\u{0020}\u{00a0}\u{1680}\u{2000}\u{2001}\u{2002}\u{2003}\u{2004}\u{2005}\u{2006}\u{2007}\u{2008}\u{2009}\u{200a}\u{202f}\u{205f}\u{3000}\u{feff}\n\r\u{2028}\u{2029}";
            $chars = $options[0] === null ? ($binary ? "\t\n\v\f\r " : $space) : $this->sameSequence($value, $options[0]);
            $first = 0;
            $last = $length;
            while ($name !== 'trim_end' && $first < $last && str_contains($chars, mb_substr($raw, $first, 1, $encoding))) {
                $first++;
            }
            while ($name !== 'trim_start' && $last > $first && str_contains($chars, mb_substr($raw, $last - 1, 1, $encoding))) {
                $last--;
            }
            return $wrap(mb_substr($raw, $first, $last - $first, $encoding));
        }
        if (token_in($name, ['pad_start', 'pad_end', 'center'])) {
            $width = integer($options[0]);
            $char = $options[1] === null ? ' ' : $this->sameSequence($value, $options[1]);
            if (mb_strlen($char, $encoding) !== 1) {
                fail('ValueError', 'Padding must have length one');
            }
            $extra = max($width - $length, 0);
            $left = $name === 'pad_start' ? $extra : ($name === 'pad_end' ? 0 : intdiv($extra, 2) + (($extra % 2 !== 0 && $width % 2 !== 0) ? 1 : 0));
            return $wrap(str_repeat($char, $left) . $raw . str_repeat($char, $extra - $left));
        }
        if ($name === 'replace') {
            $old = $this->sameSequence($value, $options[0]);
            $replacement = $this->sameSequence($value, $options[1]);
            $count = $options[2] === null ? PHP_INT_MAX : integer($options[2]);
            if ($count < 0) {
                fail('ValueError', 'Count must be nonnegative');
            }
            if ($old === '') {
                $result = '';
                $pieces = mb_str_split($raw, 1, $encoding);
                for ($index = 0; $index <= count($pieces); $index++) {
                    if ($count-- > 0) {
                        $result .= $replacement;
                    }
                    if ($index < count($pieces)) {
                        $result .= $pieces[$index];
                    }
                }
                return $wrap($result);
            }
            $result = '';
            $rest = $raw;
            while ($count > 0 && ($position = strpos($rest, $old)) !== false) {
                $result .= substr($rest, 0, $position) . $replacement;
                $rest = substr($rest, $position + strlen($old));
                $count--;
            }
            return $wrap($result . $rest);
        }
        if (token_in($name, ['split', 'split_last', 'partition', 'partition_last'])) {
            $separator = $this->sameSequence($value, $options[0]);
            if ($separator === '') {
                fail('ValueError', 'Empty separator');
            }
            $reverse = str_ends_with($name, '_last');
            if (str_starts_with($name, 'partition')) {
                $position = $reverse ? strrpos($raw, $separator) : strpos($raw, $separator);
                $parts = $position === false ? ($reverse ? ['', '', $raw] : [$raw, '', '']) : [substr($raw, 0, $position), $separator, substr($raw, $position + strlen($separator))];
            } else {
                $count = $options[1] === null ? PHP_INT_MAX : integer($options[1]);
                if ($count < 0) {
                    fail('ValueError', 'Count must be nonnegative');
                }
                $parts = [];
                $rest = $raw;
                while ($count > 0 && ($position = $reverse ? strrpos($rest, $separator) : strpos($rest, $separator)) !== false) {
                    if ($reverse) {
                        array_unshift($parts, substr($rest, $position + strlen($separator)));
                        $rest = substr($rest, 0, $position);
                    } else {
                        $parts[] = substr($rest, 0, $position);
                        $rest = substr($rest, $position + strlen($separator));
                    }
                    $count--;
                }
                if ($reverse) {
                    array_unshift($parts, $rest);
                } else {
                    $parts[] = $rest;
                }
            }
            return new ArrayValue(array_map($wrap, $parts));
        }
        if ($name === 'encode' || $name === 'decode') {
            return $this->textEncoding($raw, $options[0], $name === 'decode');
        }
        fail('KeyError', 'No member: ' . $name);
    }
}

trait ContainerMethods
{
    public function commitContainer(ArrayValue|ObjectValue $value, ArrayValue|ObjectValue $replacement): mixed
    {
        if ($value->locked) {
            fail('TypeError', 'Container is frozen');
        }
        foreach ($replacement instanceof ArrayValue ? $replacement->items : $replacement->values() as $item) {
            $this->validateWrite($value, $item);
        }
        if ($value instanceof ArrayValue) {
            $value->items = $replacement->items;
        } else {
            $value->replace($replacement);
        }
        return $value;
    }
    public function objectUpdate(ObjectValue $value, mixed $other, Context $ctx): ObjectValue
    {
        $result = clone $value;
        foreach ($this->iterate($other, $ctx) as $pair) {
            if (is_string($pair)) {
                $pair = new ArrayValue([$pair, null]);
            }
            if (!$pair instanceof ArrayValue || count($pair) !== 2 || !is_string($pair[0])) {
                fail('TypeError', 'Expected keys or [string key, value] pairs');
            }
            $result[$pair[0]] = $pair[1];
        }
        return $this->commitContainer($value, $result);
    }
    public function objectMethod(ObjectValue $value, string $name, array $options, Context $ctx): mixed
    {
        if (token_in($name, ['get', 'has_key', 'set_default', 'remove', 'delete'])) {
            $key = $options[0];
            if (!is_string($key)) {
                fail('TypeError', 'Object key must be string');
            }
            if ($name === 'get') {
                return $value->get($key, $options[1]);
            }
            if ($name === 'has_key') {
                return $value->has($key);
            }
            if ($name === 'set_default') {
                if ($value->has($key)) {
                    return $value[$key];
                }
                $this->validateWrite($value, $options[1]);
                $value[$key] = $options[1];
                return $options[1];
            }
            if ($value->locked) {
                fail('TypeError', 'Container is frozen');
            }
            if (!$value->has($key)) {
                if ($name === 'remove' || count($options) === 2) {
                    return $options[1];
                }
                fail('KeyError', $key);
            }
            $old = $value[$key];
            unset($value[$key]);
            return $name === 'remove' || count($options) === 2 ? $old : $value;
        }
        if ($name === 'keys') {
            return new ArrayValue($value->keys());
        }
        if ($name === 'values') {
            return new ArrayValue($value->values());
        }
        if ($name === 'items') {
            return new ArrayValue(array_map(static fn (string $key): ArrayValue => new ArrayValue([$key, $value[$key]]), $value->keys()));
        }
        if ($name === 'clear') {
            return $this->commitContainer($value, new ObjectValue());
        }
        if ($name === 'update') {
            return $this->objectUpdate($value, $options[0], $ctx);
        }
        if (token_in($name, ['keys_equal', 'is_subset', 'is_superset', 'is_disjoint'])) {
            $other = $options[0];
            if (!$other instanceof ObjectValue) {
                fail('TypeError', 'Expected object');
            }
            $left = $value->keys();
            $right = $other->keys();
            return match ($name) {
                'keys_equal' => count($left) === count($right) && array_diff($left, $right) === [], 'is_subset' => array_diff($left, $right) === [], 'is_superset' => array_diff($right, $left) === [], 'is_disjoint' => array_intersect($left, $right) === []
            };
        }
        $operation = str_ends_with($name, '_update') ? substr($name, 0, -7) : $name;
        if (token_in($operation, ['union', 'intersection', 'difference', 'symmetric_difference'])) {
            if ($operation === 'symmetric_difference' && count($options) !== 1) {
                fail('TypeError', 'symmetric_difference expects one object');
            }
            $result = clone $value;
            foreach ($options as $other) {
                if (!$other instanceof ObjectValue) {
                    fail('TypeError', 'Expected object');
                }
                $left = $result->keys();
                $right = $other->keys();
                $keys = match ($operation) {
                    'union' => [...$left, ...array_diff($right, $left)], 'intersection' => array_intersect($left, $right),
                    'difference' => array_diff($left, $right), 'symmetric_difference' => [...array_diff($left, $right), ...array_diff($right, $left)],
                };
                $next = new ObjectValue();
                foreach ($keys as $key) {
                    $next[$key] = $result->has($key) ? $result[$key] : $other[$key];
                } $result = $next;
            }
            // Set operations produce new, unconstrained containers.
            $result->constraint = null;
            $result->locked = false;
            $result->typeObject = null;
            return str_ends_with($name, '_update') ? $this->commitContainer($value, $result) : $result;
        }
        fail('KeyError', 'No member: ' . $name);
    }
    public function arrayMethod(ArrayValue $value, string $name, array $options, Context $ctx): mixed
    {
        if (token_in($name, ['map', 'filter', 'each'])) {
            if (!$this->isCallable($options[0])) {
                fail('TypeError', 'Expected a function');
            }
            $output = new ArrayValue();
            $result = null;
            foreach ($value->items as $index => $item) {
                $result = $this->call($options[0], [$item], new ObjectValue(), $ctx->with(previous: $index));
                if ($name === 'map' || $name === 'filter' && boolean($result)) {
                    $output[] = $name === 'filter' ? $item : $result;
                }
            }
            return $name === 'each' ? $result : $output;
        }
        if ($name === 'sort') {
            $sorted = $value->items;
            usort($sorted, function (mixed $left, mixed $right) use ($options, $ctx): int {
                $result = $options === [] ? spaceship($left, $right) : $this->call($options[0], [$left, $right], new ObjectValue(), $ctx);
                if (kind($result) !== 'number' || is_float($result) && is_nan($result)) {
                    fail('TypeError', 'Comparator must return a non-NaN number');
                }
                return $result <=> 0;
            });
            return new ArrayValue($sorted);
        }
        if (token_in($name, ['sum', 'min', 'max'])) {
            foreach ($value as $item) {
                if (kind($item) !== 'number') {
                    fail('TypeError', 'Expected number elements');
                }
            }
            if (count($value) === 0 && $name !== 'sum') {
                fail('ValueError', 'Empty array');
            }
            return match ($name) {
                'sum' => array_sum($value->items), 'min' => min($value->items), 'max' => max($value->items)
            };
        }
        if ($name === 'join') {
            if (!is_string($options[0])) {
                fail('TypeError', 'Separator must be string');
            }
            return implode($options[0], array_map(display(...), $value->items));
        }
        if (token_in($name, ['push', 'insert', 'extend'])) {
            $items = $name === 'extend' ? $options[0] : new ArrayValue([$options[0]]);
            if (!$items instanceof ArrayValue) {
                fail('TypeError', 'Expected array');
            }
            $offset = $name === 'push' || $name === 'extend' && $options[1] === null ? count($value) : integer($options[1]);
            if ($offset < 0) {
                $offset += count($value);
            }
            if ($offset < 0 || $offset > count($value)) {
                fail('IndexError', 'Index out of range');
            }
            $result = clone $value;
            array_splice($result->items, $offset, 0, $items->items);
            return $this->commitContainer($value, $result);
        }
        if ($name === 'pop' || $name === 'remove') {
            if ($value->locked) {
                fail('TypeError', 'Container is frozen');
            }
            $offset = $this->index($value, $name === 'pop' ? -1 : $options[0]);
            return array_splice($value->items, $offset, 1)[0];
        }
        if ($name === 'delete') {
            [$first, $last] = $this->sliceBounds(count($value), $options[0], $options[1], 1);
            $result = clone $value;
            array_splice($result->items, $first, max(0, $last - $first));
            return $this->commitContainer($value, $result);
        }
        if ($name === 'clear') {
            return $this->commitContainer($value, new ArrayValue());
        }
        return $this->sequenceMethod($value, $name, $options, $ctx);
    }
    public function sliceBounds(int $length, mixed $start, mixed $end, int $step): array
    {
        $normalize = static function (mixed $offset, int $fallback) use ($length, $step): int {
            if ($offset === null) {
                return $fallback;
            }
            $offset = integer($offset);
            if ($offset < 0) {
                $offset += $length;
            }
            return min(max($offset, $step > 0 ? 0 : -1), $step > 0 ? $length : $length - 1);
        };
        return [$normalize($start, $step > 0 ? 0 : $length - 1), $normalize($end, $step > 0 ? $length : -1)];
    }
    public function sequenceMethod(mixed $value, string $name, array $options, Context $ctx): mixed
    {
        $binary = $value instanceof BinaryValue;
        $raw = $value instanceof ArrayValue ? $value->items : ($binary ? str_split($value->bytes) : mb_str_split($value, 1, 'UTF-8'));
        $wrap = static fn (array $items): mixed => $value instanceof ArrayValue ? new ArrayValue($items) : ($binary ? new BinaryValue(implode('', $items)) : implode('', $items));
        if ($name === 'get') {
            $offset = integer($options[0]);
            if ($offset < 0) {
                $offset += count($raw);
            }
            return $offset < 0 || $offset >= count($raw) ? $options[1] : ($binary ? new BinaryValue($raw[$offset]) : $raw[$offset]);
        }
        if ($name === 'slice' || $name === 'reverse') {
            [$start, $end, $step] = $name === 'reverse' ? [null, null, -1] : $options;
            $step = integer($step);
            if ($step === 0) {
                fail('ValueError', 'Slice step cannot be zero');
            }
            [$first, $last] = $this->sliceBounds(count($raw), $start, $end, $step);
            $result = [];
            for ($offset = $first; $step > 0 ? $offset < $last : $offset > $last; $offset += $step) {
                $result[] = $raw[$offset];
            }
            return $wrap($result);
        }
        if ($name === 'repeat') {
            $count = max(0, integer($options[0]));
            $result = [];
            for ($index = 0; $index < $count; $index++) {
                array_push($result, ...$raw);
            }
            return $wrap($result);
        }
        if (token_in($name, ['index', 'index_last', 'find', 'count']) && $value instanceof ArrayValue) {
            $test = $options[0];
            if ($name === 'count') {
                return count(array_filter($raw, static fn (mixed $item): bool => matches($item, $test)));
            }
            $offset = $options[1] === null ? count($raw) : integer($options[1]);
            $offset = min(max($offset, 0), $name === 'index_last' ? count($raw) - 1 : count($raw));
            $found = -1;
            for ($index = $offset; $name === 'index_last' ? $index >= 0 : $index < count($raw); $index += $name === 'index_last' ? -1 : 1) {
                if (matches($raw[$index], $test)) {
                    $found = $index;
                    break;
                }
            }
            return $name === 'find' ? $found >= 0 : $found;
        }
        if ($name === 'chunk' || $name === 'chunk_exact') {
            $size = integer($options[0]);
            if ($size <= 0) {
                fail('ValueError', 'Chunk size must be positive');
            }
            $padding = array_key_exists(1, $options) ? $options[1] : omitted();
            if (!$padding instanceof Omitted && !$value instanceof ArrayValue) {
                if ($binary && kind($padding) === 'number') {
                    $byte = integer($padding);
                    if ($byte < 0 || $byte > 255) {
                        fail('ValueError', 'Byte outside range');
                    } $padding = chr($byte);
                } else {
                    $padding = $this->sameSequence($value, $padding);
                }
                if (($binary ? strlen($padding) : mb_strlen($padding, 'UTF-8')) !== 1) {
                    fail('ValueError', 'Padding must have length one');
                }
            }
            $result = new ArrayValue();
            for ($offset = 0; $offset < count($raw); $offset += $size) {
                $part = array_slice($raw, $offset, $size);
                if (count($part) < $size) {
                    if ($name === 'chunk_exact') {
                        break;
                    }
                    if (!$padding instanceof Omitted) {
                        $part = array_pad($part, $size, $padding);
                    }
                }
                $result[] = $wrap($part);
            }
            return $result;
        }
        if ($value instanceof ArrayValue) {
            fail('KeyError', 'No member: ' . $name);
        }
        return $this->textMethod($value, $name, $options, $ctx);
    }
    public function sameSequence(mixed $value, mixed $other): string
    {
        if ($value instanceof BinaryValue && is_string($other)) {
            $other = $this->binaryConstruct($other);
        }
        if (kind($value) !== kind($other)) {
            fail('TypeError', 'Expected ' . kind($value));
        }
        return $other instanceof BinaryValue ? $other->bytes : $other;
    }
}
function matches(mixed $left, mixed $right): bool
{
    if (kind($left) !== kind($right)) {
        return false;
    }
    if ($left instanceof ArrayValue) {
        if (count($left) !== count($right)) {
            return false;
        }
        foreach ($left as $index => $item) {
            if (!matches($item, $right[$index])) {
                return false;
            }
        }
        return true;
    }
    if ($left instanceof ObjectValue) {
        if (count($left) !== count($right)) {
            return false;
        }
        foreach ($left->keys() as $key) {
            if (!$right->has($key) || !matches($left[$key], $right[$key])) {
                return false;
            }
        }
        return true;
    }
    return equal($left, $right);
}
const HTML_NAMES = ['lt;' => '<', 'gt;' => '>', 'amp;' => '&', 'quot;' => '"', 'apos;' => '\'', 'nbsp;' => "\u{a0}", 'copy;' => '©', 'reg;' => '®', 'yen;' => '¥'];

function html_unescape(string $text): string
{
    $legacy = [0x80 => 0x20ac, 0x82 => 0x201a, 0x83 => 0x0192, 0x84 => 0x201e, 0x85 => 0x2026, 0x86 => 0x2020, 0x87 => 0x2021, 0x88 => 0x02c6, 0x89 => 0x2030, 0x8a => 0x0160, 0x8b => 0x2039, 0x8c => 0x0152, 0x8e => 0x017d, 0x91 => 0x2018, 0x92 => 0x2019, 0x93 => 0x201c, 0x94 => 0x201d, 0x95 => 0x2022, 0x96 => 0x2013, 0x97 => 0x2014, 0x98 => 0x02dc, 0x99 => 0x2122, 0x9a => 0x0161, 0x9b => 0x203a, 0x9c => 0x0153, 0x9e => 0x017e, 0x9f => 0x0178];
    return preg_replace_callback('/&(?:#[xX][0-9a-fA-F]+;?|#[0-9]+;?|[a-zA-Z][a-zA-Z0-9]*;)/', static function (array $match) use ($legacy): string {
        $body = substr($match[0], 1);
        if ($body[0] === '#') {
            $hex = strtolower($body[1] ?? '') === 'x';
            $digits = ltrim(rtrim(substr($body, $hex ? 2 : 1), ';'), '0');
            $number = strlen($digits) > ($hex ? 6 : 7) ? 0x110000 : ($hex ? hexdec($digits === '' ? '0' : $digits) : (int)$digits);
            if ($number === 0 || $number > 0x10ffff || $number >= 0xd800 && $number <= 0xdfff) {
                return "\u{fffd}";
            }
            return mb_chr($legacy[$number] ?? $number, 'UTF-8');
        }
        return HTML_NAMES[$body] ?? $match[0];
    }, $text);
}
trait JsonCode
{
    public function typeReference(TypeValue $type): array
    {
        return $type->moduleName !== null ? [$type->moduleName, $type->name] : [$type->name];
    }
    public function jsonCode(mixed $value, bool $serialize, Context $ctx): mixed
    {
        $type = $this->valueType($value);
        $custom = $type?->base !== null;
        $raw = $value instanceof Instance ? $value->payload : $value;
        $name = $type?->root()->name ?? kind($raw);
        $child = fn (mixed $item, bool $mode): mixed => $this->call($this->member($item, 'to_json_code', '.', $ctx), [$item, $mode], new ObjectValue(), $ctx);
        $code = function (array $args) use ($type, $serialize): ArrayValue {
            $result = new ArrayValue([...$this->typeReference($type), '@', ...$args]);
            return $serialize ? $result : new ArrayValue([':', $result]);
        };
        if (token_in($name, ['function', 'type', 'iterator', 'stream', 'native'])) {
            return display($value);
        }
        if ($name === 'regexp') {
            return $code([$raw->pattern, $raw->flags]);
        }
        if (is_object($value)) {
            if ($this->jsonActive->offsetExists($value)) {
                fail('ValueError', 'Cannot serialize a cycle');
            } $this->jsonActive->offsetSet($value);
        }
        try {
            if (token_in($name, ['array', 'object', 'namespace'])) {
                $mode = $custom || $name === 'namespace' || ($raw instanceof ArrayValue || $raw instanceof ObjectValue) && $raw->constraint !== null || $raw->locked ? true : $serialize;
                if ($name === 'array') {
                    $body = new ArrayValue(array_map(fn (mixed $item): mixed => $child($item, $mode), $raw->items));
                    if ($mode && is_string($body->items[0] ?? null)) {
                        array_unshift($body->items, '');
                    } elseif (!$mode && token_in($raw->items[0] ?? null, ['spoon', ':'])) {
                        $body = new ArrayValue([':', new ArrayValue(['', ...array_map(fn (mixed $item): mixed => $child($item, true), $raw->items)])]);
                    }
                } else {
                    $contents = $name === 'namespace' ? $raw->values : $raw;
                    $body = new ObjectValue();
                    foreach ($contents->keys() as $key) {
                        $body[$key] = $child($contents[$key], $mode);
                    }
                }
                $spec = null;
                if ($name === 'namespace') {
                    $spec = new ObjectValue();
                    foreach ($raw->constraints->keys() as $key) {
                        if ($raw->constraints[$key] !== []) {
                            $spec[$key] = new ArrayValue(['', ...array_map(fn (TypeSpec $item): mixed => is_string($item->head) ? $item->head : new ArrayValue($this->typeReference($item->head)), $raw->constraints[$key])]);
                        }
                    }
                } elseif ($raw->constraint !== null) {
                    $spec = new ArrayValue(['', ...array_map(fn (mixed $item): mixed => is_string($item) ? $item : new ArrayValue($this->typeReference($item)), $raw->constraint)]);
                }
                if ($raw->locked) {
                    if ($name === 'namespace') {
                        $created = new ArrayValue([...$this->typeReference($type), '@', $body, $spec]);
                        $result = new ArrayValue([':', $created, '.', 'set_type', '@', 'frozen']);
                        return $serialize ? $result : new ArrayValue([':', $result]);
                    }
                    $spec = new ArrayValue([...($spec?->items ?? ['']), 'frozen']);
                }
                return $custom || $name === 'namespace' || $spec !== null ? $code($spec !== null ? [$body, $spec] : [$body]) : $body;
            }
            if ($name === 'binary') {
                return $code([byte_encode($raw->bytes)]);
            }
            if ($custom) {
                return $code([$raw]);
            }
            if ($name === 'number' && is_float($raw) && !is_finite($raw) && !$serialize) {
                return new ArrayValue([':', new ArrayValue(['number', '@', display($raw)])]);
            }
            return $raw;
        } finally {
            if (is_object($value)) {
                $this->jsonActive->offsetUnset($value);
            }
        }
    }
}

trait TypeConstruction
{
    public function builtinConstruct(TypeValue $type, array $args, Context $ctx): mixed
    {
        $name = $type->name;
        if ($name === 'type') {
            if (count($args) !== 1) {
                fail('TypeError', 'type requires one value');
            }
            return $this->valueType($args[0]);
        }
        if ($args === []) {
            $defaults = ['null' => null, 'boolean' => false, 'number' => 0, 'string' => '', 'binary' => new BinaryValue(), 'array' => new ArrayValue(), 'object' => new ObjectValue(), 'namespace' => null];
            if (!array_key_exists($name, $defaults)) {
                fail('TypeError', $name . ' requires initialization arguments');
            }
            $args = [$defaults[$name]];
        }
        $value = $args[0];
        if ($name === 'namespace') {
            if (count($args) > 2 || $value !== null && !$value instanceof ObjectValue && !$value instanceof NamespaceValue) {
                fail('TypeError', 'Invalid namespace arguments');
            }
            $result = new NamespaceValue($value instanceof NamespaceValue ? $value : null);
            if ($value instanceof ObjectValue) {
                $result->values = clone $value;
            }
            if (count($args) === 2) {
                $this->namespaceConstraints($result, $args[1], $ctx);
            }
            return $result;
        }
        if ($name === 'array' || $name === 'object') {
            if (count($args) > 2) {
                fail('TypeError', 'Invalid container arguments');
            }
            $result = $name === 'array' ? ($value instanceof ArrayValue ? new ArrayValue($value->items) : new ArrayValue(iterator_to_array($this->iterate($value, $ctx), false))) : ($value instanceof ObjectValue ? new ObjectValue($value) : $this->objectUpdate(new ObjectValue(), $value, $ctx));
            if (($value instanceof ArrayValue || $value instanceof ObjectValue) && kind($value) === $name) {
                $result->constraint = $value->constraint;
                $result->locked = $value->locked;
            }
            if (count($args) === 2) {
                $this->containerConstraints($result, $args[1], $ctx);
            }
            return $result;
        }
        if ($name === 'native') {
            if (count($args) !== 1) {
                fail('TypeError', 'native requires one value');
            }
            return $value instanceof NativeValue ? $value : ($this->isCallable($value) ? $this->nativeCallback($value, $ctx) : new NativeValue($this->outgoing($value, $ctx)));
        }
        if ($name === 'binary') {
            return $this->binaryConstruct(...$args);
        }
        if ($name === 'number' || $name === 'string') {
            return $this->scalar($value, $name, ...array_slice($args, 1));
        }
        if (count($args) !== 1) {
            fail('TypeError', 'Expected one value');
        }
        if ($value instanceof Instance) {
            $value = $value->payload;
        }
        if (kind($value) === $name) {
            return $value;
        }
        if ($name === 'boolean' && token_in(kind($value), ['null', 'boolean', 'number', 'string', 'array', 'object'])) {
            return !($value === null || $value === false || is_int($value) && $value === 0 || is_float($value) && $value == 0 || is_string($value) && $value === '' || ($value instanceof ArrayValue || $value instanceof ObjectValue) && count($value) === 0);
        }
        fail('TypeError', 'Cannot convert ' . kind($value) . ' to ' . $name);
    }
    public function constructType(TypeValue $type, array $args, ObjectValue $kwargs, Context $ctx): mixed
    {
        if ($type->builtin && $type->base === null) {
            if (count($kwargs) !== 0) {
                fail('TypeError', 'Constructors require positional arguments');
            }
            return $this->builtinConstruct($type, $args, $ctx);
        }
        $root = $type->root();
        $target = match ($root->name) {
            'array' => new ArrayValue(), 'object' => new ObjectValue(), 'namespace' => new NamespaceValue(), default => new Instance($type)
        };
        $target->typeObject = $type;
        $frame = new InitializationFrame('instance', $type);
        $this->initializations[$target] = $frame;
        try {
            $this->call($type->members['init'], [$target, ...$args], $kwargs, $ctx);
            if (!$frame->done) {
                $this->call($root->members['init'], [$target], new ObjectValue(), $ctx);
            }
            return $target;
        } finally {
            unset($this->initializations[$target]);
        }
    }
    public function copyMembers(mixed $value, ?\SplObjectStorage $memo = null): mixed
    {
        $memo ??= new \SplObjectStorage();
        if (is_object($value) && $memo->offsetExists($value)) {
            return $memo[$value];
        }
        if (!$value instanceof Instance && !$value instanceof NamespaceValue && !$value instanceof ArrayValue && !$value instanceof ObjectValue) {
            return $value;
        }
        $result = clone $value;
        $memo[$value] = $result;
        if ($value instanceof Instance) {
            $result->payload = $this->copyMembers($value->payload, $memo);
        } elseif ($value instanceof NamespaceValue) {
            $result->values = $this->copyMembers($value->values, $memo);
            $result->constraints = $this->copyMembers($value->constraints, $memo);
        } elseif ($value instanceof ArrayValue) {
            $result->items = array_map(fn (mixed $item): mixed => $this->copyMembers($item, $memo), $value->items);
        } else {
            foreach ($value->keys() as $key) {
                $result[$key] = $this->copyMembers($value[$key], $memo);
            }
        }
        return $result;
    }
    public function defineType(array $args, Context $ctx, bool $extension = false): TypeValue
    {
        if (count($args) !== 3) {
            fail('TypeError', 'type requires name, base, definition code');
        }
        $name = $this->evaluate($args[0], $ctx);
        if (!is_string($name) || $name === '' || isset($this->syntax[$name])) {
            fail('TypeError', 'Invalid type definition');
        }
        if ($ctx->scope->globalScope()->values->has($name) || $extension && $this->types->has($name)) {
            fail('TypeError', 'Cannot replace this type name');
        }
        $base = $this->resolveType($this->evaluate($args[1], $ctx), $ctx);
        $initial = $this->copyMembers($base->members);
        $local = $ctx->with(scope: new NamespaceValue($ctx->scope), previous: $initial, inFunction: true);
        if (!$extension && !$args[2] instanceof ArrayValue) {
            fail('TypeError', 'type requires definition code');
        }
        try {
            $options = $extension ? $args[2]($initial) : $this->sequence($args[2], $local);
        } catch (ReturnSignal $signal) {
            $options = $signal->value;
        }
        if (!$options instanceof ObjectValue) {
            fail('TypeError', 'Type definition must return object');
        }
        foreach (['type_name', 'base_type', 'root_type'] as $reserved) {
            if ($options->has($reserved)) {
                fail('TypeError', 'Reserved type information');
            }
        }
        $type = new TypeValue($name);
        $type->base = $base;
        $type->moduleName = $this->module_name;
        $type->builtin = $extension;
        $type->operations = $base->operations;
        $type->members = clone $options;
        foreach (['init', 'init_type'] as $key) {
            if (!$type->members->has($key)) {
                $type->members[$key] = $base->members[$key];
            }
            if (!$this->isCallable($type->members[$key])) {
                fail('TypeError', $key . ' must be callable');
            }
            if ($extension) {
                $type->members[$key] = new InitializationHook($type, $key === 'init_type', $type->members[$key]);
            }
        }
        $frame = new InitializationFrame('type', $type);
        $this->initializations[$type] = $frame;
        try {
            $this->call($type->members['init_type'], [$type], new ObjectValue(), $ctx);
            if (!$frame->done) {
                $this->call($type->root()->members['init_type'], [$type], new ObjectValue(), $ctx);
            }
        } finally {
            unset($this->initializations[$type]);
        }
        if ($ctx->scope->globalScope()->values->has($name) || $extension && $this->types->has($name)) {
            fail('TypeError', 'Cannot replace this type name');
        }
        $this->types[$name] = $type;
        $ctx->scope->globalScope()->values[$name] = $type;
        if ($extension) {
            $this->context->scope->globalScope()->values[$name] = $type;
        }
        return $type;
    }
    public function scalar(mixed $value, string $name, mixed ...$options): mixed
    {
        if ($value instanceof Instance) {
            $value = $value->payload;
        }
        if ($value instanceof BinaryValue) {
            return $name === 'number' ? $this->binaryNumber($value, ...$options) : $this->binaryString($value, ...$options);
        }
        if ($options === []) {
            if ($name === 'string') {
                return display($value);
            }
            if (is_int($value) || is_float($value)) {
                return $value;
            }
            if (is_bool($value)) {
                return (int)$value;
            }
            if (is_string($value)) {
                if (in_array($value, ['NaN', 'Infinity', '-Infinity'], true)) {
                    return $value === 'NaN' ? NAN : ($value === '-Infinity' ? -INF : INF);
                }
                if (preg_match('/^-?(?:0|[1-9][0-9]*)(?:\.[0-9]+)?(?:[eE][+-]?[0-9]+)?$/D', $value) === 1) {
                    return $value + 0;
                }
            }
            fail('TypeError', 'Cannot convert ' . kind($value) . ' to ' . $name);
        }
        if (count($options) !== 1 || !is_string($options[0])) {
            fail('TypeError', 'Expected one conversion format');
        }
        $mode = strtolower($options[0]);
        $formats = ['hex' => [16, 'x', '[0-9a-fA-F]+'], 'oct' => [8, 'o', '[0-7]+'], 'bin' => [2, 'b', '[01]+']];
        if ($name === 'number' && is_string($value)) {
            if ($mode === 'unicode') {
                if (mb_strlen($value, 'UTF-8') !== 1) {
                    fail('ValueError', 'Expected one Unicode code point');
                }
                return mb_ord($value, 'UTF-8');
            }
            if (isset($formats[$mode])) {
                [$base, $prefix, $pattern] = $formats[$mode];
                if (preg_match('/^[+-]?0[' . $prefix . strtoupper($prefix) . ']' . $pattern . '$/D', $value) !== 1) {
                    fail('ValueError', 'Invalid prefixed integer');
                }
                $digits = substr(ltrim($value, '+-'), 2);
                $number = 0;
                foreach (str_split(strtolower($digits)) as $digit) {
                    $number = $number * $base + strpos('0123456789abcdef', $digit);
                }
                return str_starts_with($value, '-') ? -$number : $number;
            }
        }
        if ($name === 'string' && kind($value) === 'number') {
            $number = integer($value);
            if ($mode === 'unicode') {
                if ($number < 0 || $number > 0x10ffff || $number >= 0xd800 && $number <= 0xdfff) {
                    fail('ValueError', 'Invalid Unicode code point');
                }
                return mb_chr($number, 'UTF-8');
            }
            if (isset($formats[$mode])) {
                [$base, $prefix] = $formats[$mode];
                $remaining = $number > 0 ? -$number : $number;
                $digits = '';
                do {
                    $digits = '0123456789abcdef'[-($remaining % $base)] . $digits;
                    $remaining = intdiv($remaining, $base);
                } while ($remaining !== 0);
                return ($number < 0 ? '-' : '') . '0' . $prefix . $digits;
            }
        }
        fail('ValueError', 'Unsupported conversion format');
    }
}

class Interpreter
{
    use Evaluation;
    use References;
    use TypeConstraints;
    use FunctionCalls;
    use Operations;
    use SyntaxFunctions;
    use NativeBoundary;
    use TypeConstruction;
    use ContainerMethods;
    use TextMethods;
    use BinaryMethods;
    use JsonCode;
    public Context $context;
    public ObjectValue $types;
    public array $syntax;
    public bool $compile_default = false;
    public ?string $module_name = null;
    public Host $host;
    public \WeakMap $callbackCache;
    public \SplObjectStorage $initializations;
    public \SplObjectStorage $jsonActive;
    public ObjectValue $nativeModules;
    public array $nativeLoading = [];
    public mixed $stdout;
    public mixed $stdin;
    public mixed $stderr;
    public \Closure $prompt;
    public \Closure $confirm;
    public \Closure $alert;
    public function __construct(mixed $stdin = null, mixed $stdout = null, mixed $stderr = null, ?callable $prompt = null, ?callable $confirm = null, ?callable $alert = null, ?Host $host = null)
    {
        $this->stdin = $stdin ?? fopen('php://stdin', 'rb');
        $this->stdout = $stdout ?? fopen('php://stdout', 'wb');
        $this->stderr = $stderr ?? fopen('php://stderr', 'wb');
        $this->prompt = $prompt !== null ? \Closure::fromCallable($prompt) : function (string $message): string {
            write_bytes($this->stdout, $message);
            fflush($this->stdout);
            $line = fgets($this->stdin);
            if ($line === false) {
                fail('EOFError', 'End of input');
            }
            return scalar_text(rtrim($line, "\r\n"));
        };
        $this->confirm = $confirm !== null ? \Closure::fromCallable($confirm) : function (string $message): bool {
            while (true) {
                $answer = ($this->prompt)($message);
                if ($answer === null) {
                    fail('CancelledError', 'Input cancelled');
                }
                if (!is_string($answer)) {
                    fail('TypeError', 'prompt must return string or null');
                } $answer = strtolower(trim($answer));
                if ($answer !== '') {
                    if (str_starts_with('yes', $answer) || str_starts_with('ok', $answer)) {
                        return true;
                    }
                    if (str_starts_with('no', $answer) || str_starts_with('cancel', $answer)) {
                        return false;
                    }
                }
            }
        };
        $this->alert = $alert !== null ? \Closure::fromCallable($alert) : fn (string $message): mixed => ($this->prompt)($message);
        $this->context = new Context(new NamespaceValue());
        $this->types = new ObjectValue();
        $this->syntax = array_fill_keys([...explode(' ', 'binder bind bind_apply unbind_receiver // !! compile exec eval run : :: throw print printf sprintf format %% if return break continue callable pos neg not inv int abs range zip product deepcopy delete spoon native_import native_eval native_callback for while try type input confirm alert json_parse json_stringify json_serialize environ require import file_request file_read file_write file_open file_close'), ''], true);
        $this->callbackCache = new \WeakMap();
        $this->initializations = new \SplObjectStorage();
        $this->jsonActive = new \SplObjectStorage();
        $this->nativeModules = new ObjectValue();
        $this->host = $host ?? new Host($this);
        $this->installTypes();
        $this->context->scope->values['io'] = new ObjectValue(['stdin' => new StandardStream($this->stdin, 'stdin'), 'stdout' => new StandardStream($this->stdout, 'stdout'), 'stderr' => new StandardStream($this->stderr, 'stderr')]);
        $this->context->scope->values['gettext'] = $this->evaluate(loads('def (message :string) :string { [message]; }'), $this->context);
        $this->context->scope->values['gettext']->compiled = new CompileCache();
        $this->context->scope->builtinValues = clone $this->context->scope->values;
    }
    public function builtinMethod(string $typeName, string $name, array $arguments, Context $ctx): mixed
    {
        [$receiver] = $arguments;
        $options = array_slice($arguments, 1);
        $value = $receiver instanceof Instance ? $receiver->payload : $receiver;
        if ($typeName === 'stream' && !token_in($name, ['to_string', 'to_json_code', 'to_array'])) {
            if ($name === 'to_iterator') {
                $iterator = (static function () use ($value): \Generator {
                    while (($line = $value->invoke('read_line')) !== '') {
                        yield $line;
                    }
                })();
                return new IteratorValue($iterator);
            }
            return $value->invoke($name, ...$options);
        }
        if ($typeName === 'native') {
            if ($name === 'is_object') {
                return is_object($value->value) && !$value->value instanceof \Closure || is_array($value->value) && !array_is_list($value->value);
            }
            if ($name === 'is_array') {
                return is_array($value->value) && array_is_list($value->value);
            }
            if ($name === 'is_callable') {
                return $this->nativeCallable($value->value);
            }
            if ($name === 'to_spoon') {
                $result = $this->normalized($value->value);
                if ($result instanceof NativeValue) {
                    fail('TypeError', 'Native value has no Spoon data representation');
                }
                return $result;
            }
            if ($name === 'can_convert') {
                $raw = $value->value;
                try {
                    $converted = $this->normalized($raw);
                    $type = $converted instanceof NativeValue ? 'unknown' : kind($converted);
                } catch (SpoonError) {
                    $type = 'unknown';
                }
                return in_array($this->types->get($type), $this->typeValues(count($options) === 1 ? $options[0] : new ArrayValue($options), $ctx), true);
            }
            if ($name === 'to_iterator') {
                $raw = $value->value;
                if (!is_array($raw) && !is_object($raw)) {
                    fail('NativeError', 'Host value is not iterable');
                }
                $iterator = (function () use ($raw): \Generator {
                    try {
                        foreach ($raw as $item) {
                            yield $this->incoming($item);
                        }
                    } catch (SpoonError $error) {
                        throw $error;
                    } catch (\Throwable $error) {
                        throw new SpoonError('NativeError', [new NativeValue($error)]);
                    }
                })();
                return new IteratorValue($iterator);
            }
        }
        if ($name === 'copy') {
            return $value instanceof ArrayValue || $value instanceof ObjectValue || $value instanceof NamespaceValue ? clone $value : $value;
        }
        if ($name === 'to_json_code') {
            return $this->jsonCode($receiver, boolean($options[0]), $ctx);
        }
        if ($name === 'length') {
            return is_string($value) ? mb_strlen($value, 'UTF-8') : ($value instanceof BinaryValue ? strlen($value->bytes) : count($value instanceof NamespaceValue ? $value->values : $value));
        }
        if ($name === 'is_empty') {
            return is_string($value) ? $value === '' : ($value instanceof BinaryValue ? $value->bytes === '' : count($value) === 0);
        }
        if ($name === 'to_string') {
            return $this->scalar($value, 'string', ...$options);
        }
        if ($name === 'to_number') {
            return $this->scalar($value, 'number', ...$options);
        }
        if ($name === 'to_binary') {
            return $this->binaryConstruct($value, ...$options);
        }
        if ($name === 'to_object') {
            return $value instanceof NamespaceValue ? clone $value->values : $this->objectUpdate(new ObjectValue(), $value, $ctx);
        }
        if ($name === 'set_type') {
            if ($value instanceof TypeValue) {
                if ($options !== ['frozen'] || $value->base === null) {
                    fail('TypeError', 'Only user types can be frozen');
                }
                $value->locked = true;
                $value->members->locked = true;
                return $value;
            }
            if ($value instanceof NamespaceValue && count($options) === 1) {
                return $this->namespaceConstraints($value, $options[0], $ctx);
            }
            return $this->containerConstraints($value, count($options) === 1 ? $options[0] : new ArrayValue($options), $ctx);
        }
        if ($name === 'to_array') {
            return new ArrayValue(iterator_to_array($this->iterate($value, $ctx), false));
        }
        if ($name === 'next') {
            return $value->nextValue();
        }
        if ($name === 'is_reiterable') {
            return $value instanceof IteratorValue ? $value->factory !== null : !($value instanceof ObjectValue && $value->has('to_iterator') || $value instanceof NamespaceValue && $value->find('to_iterator') !== null);
        }
        if ($name === 'to_iterator') {
            if ($value instanceof IteratorValue) {
                return $value->factory !== null ? new IteratorValue(($value->factory)()) : $value;
            }
            $iterator = (static function () use ($value): \Generator {
                if (is_string($value)) {
                    foreach (mb_str_split($value, 1, 'UTF-8') as $character) {
                        yield $character;
                    }
                } elseif ($value instanceof BinaryValue) {
                    foreach (str_split($value->bytes) as $byte) {
                        yield new BinaryValue($byte);
                    }
                } elseif ($value instanceof ObjectValue || $value instanceof NamespaceValue) {
                    $items = $value instanceof NamespaceValue ? $value->values : $value;
                    foreach ($items->keys() as $key) {
                        yield new ArrayValue([$key, $items[$key]]);
                    }
                } else {
                    yield from $value;
                }
            })();
            return new IteratorValue($iterator);
        }
        if ($typeName === 'array') {
            return $this->arrayMethod($value, $name, $options, $ctx);
        }
        if ($typeName === 'object') {
            return $this->objectMethod($value, $name, $options, $ctx);
        }
        if ($typeName === 'string' || $typeName === 'binary') {
            return $this->sequenceMethod($value, $name, $options, $ctx);
        }
        if ($typeName === 'number') {
            if ($name === 'int') {
                return truncate_number($value);
            }
            if ($name === 'abs') {
                return abs($value);
            }
            if ($name === 'round') {
                $precision = integer($options[0]);
                $mode = $options[1];
                $modes = ['half_away_from_zero' => PHP_ROUND_HALF_UP, 'half_towards_zero' => PHP_ROUND_HALF_DOWN, 'half_even' => PHP_ROUND_HALF_EVEN];
                if (!is_string($mode) || !isset($modes[$mode])) {
                    fail('ValueError', 'Invalid rounding mode');
                }
                if (!is_finite($value) || $precision > 400) {
                    return $value;
                }
                if (is_int($value) && $precision >= 0) {
                    return $value;
                }
                if ($precision < -400) {
                    return 0;
                }
                return round($value, $precision, $modes[$mode]);
            }
        }
        fail('KeyError', 'No member: ' . $name);
    }
    public function dumps(mixed $value): string
    {
        $code = $this->call($this->member($value, 'to_json_code', '.', $this->context), [$value, true], new ObjectValue(), $this->context);
        return dumps(new ArrayValue(['spoon', $code]));
    }
}

function report_error(\Throwable $error, mixed $stderr): void
{
    if ($error instanceof SpoonError) {
        write_bytes($stderr, $error->name . ($error->payload === [] ? '' : ': ' . implode(' ', array_map(display(...), $error->payload))) . "\n");
        foreach (array_reverse($error->locations) as $location) {
            write_bytes($stderr, $location . "\n");
        }
    } else {
        write_bytes($stderr, get_class($error) . ': ' . $error->getMessage() . "\n");
    }
}
function repl(Interpreter $vm): void
{
    $buffer = '';
    $terminal = function_exists('stream_isatty') && stream_isatty($vm->stdin);
    while (true) {
        if ($terminal) {
            write_bytes($vm->stdout, $buffer === '' ? 'spoon> ' : '... ');
            fflush($vm->stdout);
        }
        $line = fgets($vm->stdin);
        if ($line === false) {
            return;
        } $buffer .= $line;
        try {
            loads($buffer);
        } catch (JSON5DecodeError $error) {
            if (preg_match('/Unterminated|Unclosed|Expected.*end|Unexpected end/i', $error->getMessage())) {
                continue;
            }
        }
        try {
            write_bytes($vm->stdout, display($vm->command($buffer, '<repl>')) . "\n");
        } catch (SpoonError|JSON5DecodeError $error) {
            report_error($error, $vm->stderr);
        }
        $buffer = '';
    }
}
function cli(array $arguments): int
{
    $code = null;
    $file = null;
    $parse = false;
    $interactive = false;
    $indent = 2;
    $help = "Usage: php spoon.php [-c CODE | FILE | -i] [--parse] [--indent N]\n";
    try {
        while ($arguments !== []) {
            $argument = array_shift($arguments);
            if ($argument === '--version') {
                echo VERSION, "\n";
                return 0;
            }
            if ($argument === '-h' || $argument === '--help') {
                echo $help;
                return 0;
            }
            if ($argument === '-c' || $argument === '--code') {
                if ($arguments === [] || $code !== null) {
                    throw new \InvalidArgumentException('Expected one source argument');
                } $code = array_shift($arguments);
            } elseif ($argument === '-i' || $argument === '--interactive') {
                $interactive = true;
            } elseif ($argument === '--parse') {
                $parse = true;
            } elseif ($argument === '--indent') {
                if ($arguments === [] || preg_match('/^[0-9]+$/D', $arguments[0]) !== 1) {
                    throw new \InvalidArgumentException('Expected nonnegative indent');
                } $indent = (int)array_shift($arguments);
            } elseif ($argument === '--') {
                if ($file !== null || count($arguments) !== 1) {
                    throw new \InvalidArgumentException('Expected one file');
                } $file = array_shift($arguments);
            } elseif (str_starts_with($argument, '-') && $argument !== '-') {
                throw new \InvalidArgumentException('Unknown option: ' . $argument);
            } elseif ($file !== null) {
                throw new \InvalidArgumentException('Expected one file');
            } else {
                $file = $argument;
            }
        }
        if ($file !== null && $code !== null || $interactive && ($file !== null || $code !== null || $parse)) {
            throw new \InvalidArgumentException('Choose a file, code, or interactive mode');
        }
    } catch (\InvalidArgumentException $error) {
        fwrite(STDERR, $error->getMessage() . "\n" . $help);
        return 2;
    }
    $vm = new Interpreter();
    try {
        if ($interactive || $code === null && $file === null && function_exists('stream_isatty') && stream_isatty(STDIN)) {
            repl($vm);
            return 0;
        }
        if ($code !== null) {
            $source = $code;
            $label = '<command>';
        } elseif ($file === null || $file === '-') {
            $source = stream_get_contents(STDIN);
            $label = '<stdin>';
        } else {
            $source = @file_get_contents($file);
            if ($source === false) {
                fail('FileNotFoundError', 'Cannot read: ' . $file);
            } $label = $vm->host->absoluteSource($file);
        }
        if ($parse) {
            echo dumps(loads($source, $label), new ObjectValue(['indent' => $indent])), "\n";
        } else {
            echo display($vm->exec($source, $label)), "\n";
        }
        return 0;
    } catch (SpoonError|JSON5DecodeError $error) {
        report_error($error, STDERR);
        return 1;
    } finally {
        $vm->host->shutdown();
    }
}






if (PHP_SAPI === 'cli' && isset($_SERVER['SCRIPT_FILENAME']) && realpath($_SERVER['SCRIPT_FILENAME']) === __FILE__) {
    exit(cli(array_slice($_SERVER['argv'], 1)));
}

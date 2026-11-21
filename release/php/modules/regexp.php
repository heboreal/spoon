<?php

declare(strict_types=1);

// MIT License; see ../../LICENSE. Reference extension using PHP PCRE2 patterns.

namespace SpoonRegexp;

use Spoon\NativeInterface;

use function Spoon\fail;
use function Spoon\integer;

final class Pattern
{
    public ?int $last = null;
    private ?string $subject = null;
    private bool $done = false;
    private string $expression;
    public function __construct(public string $pattern, public string $flags)
    {
        if (preg_match('/^[im]*$/D', $flags) !== 1 || count(array_unique(str_split($flags))) !== strlen($flags)) {
            fail('ValueError', 'Invalid regexp flags');
        }
        $escaped = '';
        $slashes = 0;
        foreach (str_split($pattern) as $char) {
            if ($char === '~' && $slashes % 2 === 0) {
                $escaped .= '\\';
            }
            $escaped .= $char;
            $slashes = $char === '\\' ? $slashes + 1 : 0;
        }
        $this->expression = '~' . $escaped . '~u' . $flags;
        $reason = null;
        set_error_handler(static function (int $severity, string $message) use (&$reason): bool {
            $reason = $message;
            return true;
        });
        try {
            $valid = preg_match($this->expression, '');
        } finally {
            restore_error_handler();
        }
        if ($valid === false) {
            fail('ValueError', $reason ?? preg_last_error_msg());
        }
    }
    public function search(string $text, mixed $index = 0, bool $resume = false): ?array
    {
        if ($resume && $index === null) {
            if ($this->subject === $text && $this->done) {
                return null;
            }
            $index = $this->subject === $text ? ($this->last ?? 0) : 0;
        }
        $index = integer($index);
        if ($index < 0) {
            fail('ValueError', 'Negative regexp index');
        }
        $result = 0;
        $match = [];
        if ($index <= mb_strlen($text, 'UTF-8')) {
            $offset = strlen(mb_substr($text, 0, $index, 'UTF-8'));
            $result = @preg_match($this->expression, $text, $match, PREG_OFFSET_CAPTURE | PREG_UNMATCHED_AS_NULL, $offset);
        }
        if ($result === false) {
            fail('ValueError', preg_last_error_msg());
        }
        $this->subject = $text;
        $this->done = $result === 0;
        $this->last = $result === 0 ? null : mb_strlen(substr($text, 0, $match[0][1] + strlen($match[0][0])), 'UTF-8') + ($match[0][0] === '' ? 1 : 0);
        return $result === 0 ? null : $match;
    }
    public function matches(string $text): array
    {
        $result = @preg_match_all($this->expression, $text, $matches, PREG_SET_ORDER | PREG_OFFSET_CAPTURE | PREG_UNMATCHED_AS_NULL);
        if ($result === false) {
            fail('ValueError', preg_last_error_msg());
        }
        return $matches;
    }
}
function limit(mixed $value): int
{
    if ($value === null) {
        return PHP_INT_MAX;
    }
    $number = integer($value);
    if ($number < 0) {
        fail('ValueError', 'Count must be nonnegative');
    } return $number;
}
function captures(array $match): array
{
    $result = [];
    foreach ($match as $key => $value) {
        if (is_int($key) && $key > 0) {
            $result[] = $value[0];
        }
    } return $result;
}
function groups(array $match): array
{
    $result = [];
    foreach ($match as $key => $value) {
        if (is_string($key)) {
            $result[$key] = $value[0];
        }
    } return $result;
}
final class Module
{
    public function spoon_setup(NativeInterface $api): void
    {
        $methods = new \Spoon\ObjectValue();
        $register = static function (string $name, array $args, callable $function) use ($api, $methods): void {
            $methods[$name] = $api->export_function('regexp_' . $name, $args, function: $function);
        };
        $register('init', ['self', 'pattern', ':', 'string', 'flags', ':', 'string', '=', ''], static function ($api, $self, $pattern, $flags): null {
            $self->payload = new Pattern($pattern, $flags);
            return null;
        });
        foreach (['match', 'test', 'search', 'exec'] as $name) {
            $register($name, ['self', 'text', ':', 'string', 'index', '=', $name === 'exec' ? null : 0], static function ($api, $self, $text, $index) use ($name): mixed {
                $match = $self->payload->search($text, $index, $name === 'exec');
                $position = $match === null ? -1 : mb_strlen(substr($text, 0, $match[0][1]), 'UTF-8');
                return match ($name) {
                    'match' => $match === null ? null : $match[0][0], 'test' => $match !== null, 'search' => $position,
                    'exec' => $match === null ? null : $api->to_object(['match' => $match[0][0], 'capture' => $api->to_array(captures($match)), 'index' => $position, 'groups' => $api->to_object(groups($match))]),
                };
            });
        }
        $register('last_index', ['self'], static fn ($api, $self): ?int => $self->payload->last);
        $register('match_all', ['self', 'text', ':', 'string', 'count', '=', null], static function ($api, $self, $text, $count): array {
            $count = limit($count);
            return $count === 0 ? [] : array_map(static fn (array $match): string => $match[0][0], array_slice($self->payload->matches($text), 0, $count));
        });
        $register('replace', ['self', 'replacement', 'text', ':', 'string', 'count', '=', null], static function ($api, $self, $replacement, $text, $count): string {
            $count = limit($count);
            if (!is_string($replacement) && !is_callable($replacement)) {
                fail('TypeError', 'Expected string or replacement function');
            }
            if ($count === 0) {
                return $text;
            } $result = '';
            $end = 0;
            foreach ($self->payload->matches($text) as $index => $match) {
                if ($index >= $count) {
                    break;
                }
                $value = is_string($replacement) ? $replacement : $api->call($replacement, $match[0][0], $api->to_array(captures($match)), mb_strlen(substr($text, 0, $match[0][1]), 'UTF-8'), $text, $api->to_object(groups($match)));
                if (!is_string($value)) {
                    fail('TypeError', 'Replacement must return string');
                }
                $result .= substr($text, $end, $match[0][1] - $end) . $value;
                $end = $match[0][1] + strlen($match[0][0]);
            }
            return $result . substr($text, $end);
        });
        $register('split', ['self', 'text', ':', 'string', 'maxsplit', '=', null], static function ($api, $self, $text, $maxsplit): array {
            $count = limit($maxsplit);
            if ($count === 0) {
                return [$text];
            } $result = [];
            $end = 0;
            foreach ($self->payload->matches($text) as $index => $match) {
                if ($index >= $count) {
                    break;
                } $result[] = substr($text, $end, $match[0][1] - $end);
                $end = $match[0][1] + strlen($match[0][0]);
            }
            $result[] = substr($text, $end);
            return $result;
        });
        $api->export_type('regexp', 'native', static function ($api, $members) use ($methods) {
            foreach ($methods->keys() as $key) {
                $members[$key] = $methods[$key];
            } return $members;
        });
    }
}

return new Module();

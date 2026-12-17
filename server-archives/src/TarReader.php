<?php

declare(strict_types=1);

namespace ServerArchives;

use Generator;
use ServerArchives\LocalArchiveStorage as Guard;

/** Validate the entire gzip/tar before replaying it with a writer. */
final class TarReader
{
    private string $buffer = '';

    private Generator $blocks;

    private function inflate(Generator $chunks, int $limit): Generator
    {
        $z = inflate_init(ZLIB_ENCODING_GZIP);
        $total = $input = 0;
        foreach ($chunks as $chunk) {
            for ($at = 0; $at < strlen($chunk); $at += 8192) {
                Guard::check(inflate_get_status($z) !== ZLIB_STREAM_END);
                $part = substr($chunk, $at, 8192);
                $input += strlen($part);
                $out = @inflate_add($z, $part);
                Guard::check($out !== false && ($total += strlen($out)) <= $limit);
                if ($out !== '') {
                    yield $out;
                }
            }
        }
        Guard::check(inflate_get_status($z) === ZLIB_STREAM_END && inflate_get_read_len($z) === $input);
    }

    private function read(int $n): string
    {
        while (strlen($this->buffer) < $n) {
            Guard::check($this->blocks->valid());
            $this->buffer .= $this->blocks->current();
            $this->blocks->next();
        }
        $result = substr($this->buffer, 0, $n);
        $this->buffer = substr($this->buffer, $n);

        return $result;
    }

    private function octal(string $field): int
    {
        $value = trim($field, " \0");
        Guard::check((bool) preg_match('/^[0-7]+$/D', $value));

        return (int) octdec($value);
    }

    public function walk(Generator $chunks, int $limit, ?callable $write = null): int
    {
        $this->blocks = $this->inflate($chunks, $limit);
        $this->buffer = '';
        $zero = str_repeat("\0", 512);
        $count = $bytes = 0;
        while (($h = $this->read(512)) !== $zero) {
            Guard::check(++$count <= 500000);
            Guard::check($this->octal(substr($h, 148, 8)) === array_sum(unpack('C*', substr_replace($h, '        ', 148, 8))));
            $type = $h[156];
            Guard::check(in_array($type, ["\0", '0', '5'], true));
            $prefix = rtrim(substr($h, 345, 155), "\0");
            $path = ($prefix === '' ? '' : $prefix.'/').rtrim(substr($h, 0, 100), "\0");
            if ($type === '5') {
                $path = rtrim($path, '/');
            }
            Guard::check(preg_match('//u', $path) === 1 && ! preg_match('/[\x00-\x1f\x7f\\\\:]/', $path));
            foreach (explode('/', $path) as $part) {
                Guard::check(! in_array($part, ['', '.', '..'], true));
            }
            $size = $this->octal(substr($h, 124, 12));
            Guard::check(($bytes += $size) <= $limit && ($type !== '5' || ! $size));
            $left = $size;
            $pull = function (int $requested) use (&$left): string|false {
                if (! $left) {
                    return false;
                }
                $n = min($left, $requested, 65536);
                $left -= $n;

                return $this->read($n);
            };
            if ($write) {
                $write($path, $type === '5', $size, $this->octal(substr($h, 100, 8)) & 0777, $pull);
            } else {
                while ($pull(65536) !== false) {
                }
            }
            Guard::check($left === 0);
            $this->read((512 - $size % 512) % 512);
        }
        Guard::check($this->read(512) === $zero && trim($this->buffer, "\0") === '');
        while ($this->blocks->valid()) {
            Guard::check(trim($this->blocks->current(), "\0") === '');
            $this->blocks->next();
        }

        return $bytes;
    }
}

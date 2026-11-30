<?php

declare(strict_types=1);
/**
 * This file is part of Hyperf.
 *
 * @link     https://www.hyperf.io
 * @document https://hyperf.wiki
 * @contact  group@hyperf.io
 * @license  https://github.com/hyperf/hyperf/blob/master/LICENSE
 */

namespace App\Support;

use RuntimeException;

/**
 * 轻量 CBOR 解码器（RFC 8949），只实现 WebAuthn 需要的数据类型：
 * 无符号/负整数、字节串、文本串、数组、map、布尔、null、简单 false/true。
 *
 * 用于解析 authenticator 返回的 attestationObject（含 authData 与 COSE 公钥），
 * 避免引入额外扩展（本机PHP可能没装 ext-cbor）。
 */
final class Cbor
{
    public static function decode(string $data): mixed
    {
        $offset = 0;
        return self::readItem($data, $offset);
    }

    private static function readItem(string $data, int &$offset): mixed
    {
        $initial = self::byte($data, $offset);
        $major = $initial >> 5;
        $additional = $initial & 0x1F;

        switch ($major) {
            case 0: // 无符号整数
                return self::readUInt($data, $offset, $additional);
            case 1: // 负整数：-1 - n
                return -1 - self::readUInt($data, $offset, $additional);
            case 2: // 字节串
                $length = self::readLength($data, $offset, $additional);

                return self::readBytes($data, $offset, $length);
            case 3: // 文本串
                $length = self::readLength($data, $offset, $additional);

                return self::readBytes($data, $offset, $length);
            case 4: // 数组
                $count = self::readLength($data, $offset, $additional);
                $items = [];
                for ($i = 0; $i < $count; ++$i) {
                    $items[] = self::readItem($data, $offset);
                }

                return $items;
            case 5: // map
                $count = self::readLength($data, $offset, $additional);
                $map = [];
                for ($i = 0; $i < $count; ++$i) {
                    $key = self::readItem($data, $offset);
                    $map[(string) $key] = self::readItem($data, $offset);
                }

                return $map;
            case 7: // 简单值 / float（WebAuthn 只需处理 true/false/null）
                return match ($additional) {
                    20 => false,
                    21 => true,
                    22 => null,
                    default => throw new RuntimeException('不支持的 CBOR 简单值: ' . $additional),
                };
        }

        throw new RuntimeException('不支持的 CBOR 主类型: ' . $major);
    }

    private static function readUInt(string $data, int &$offset, int $additional): int
    {
        if ($additional < 24) {
            return $additional;
        }
        $bytes = match ($additional) {
            24 => 1,
            25 => 2,
            26 => 4,
            27 => 8,
            default => throw new RuntimeException('无效的 CBOR 整数长度: ' . $additional),
        };
        $raw = self::readBytes($data, $offset, $bytes);
        $value = 0;
        for ($i = 0; $i < $bytes; ++$i) {
            $value = ($value << 8) | ord($raw[$i]);
        }

        return $value;
    }

    private static function readLength(string $data, int &$offset, int $additional): int
    {
        return self::readUInt($data, $offset, $additional);
    }

    private static function byte(string $data, int &$offset): int
    {
        if ($offset >= strlen($data)) {
            throw new RuntimeException('CBOR 数据意外结束');
        }

        return ord($data[$offset++]);
    }

    private static function readBytes(string $data, int &$offset, int $length): string
    {
        if ($length < 0 || $offset + $length > strlen($data)) {
            throw new RuntimeException('CBOR 数据长度不足');
        }
        $chunk = substr($data, $offset, $length);
        $offset += $length;

        return $chunk;
    }
}

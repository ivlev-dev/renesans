# Пакет `renesans/network-policy`

> Сгенерировано `scripts/generate-api-reference.php`. Не редактируйте вручную.

[← API Reference](index.md)

Namespace: `Renesans\NetworkPolicy`. Публичных типов: 1.

## `Renesans\NetworkPolicy\IpAddressPolicy`

**final class** · namespace `Renesans\NetworkPolicy`

Shared SSRF address policy: rejects loopback, private, link-local, special-purpose, transition and otherwise non-global-unicast IPv4/IPv6 addresses. Only global unicast addresses (IPv6 2000::/3) outside the IANA special-purpose registry are considered public.

**Methods**

- `public static function blockedRange(string $ip): ?string` — Returns the blocked range that matched the address, or null when the address is public unicast. Invalid input is treated as blocked.
- `public static function isBlocked(string $ip): bool`
- `public static function isLoopback(string $ip): bool`
- `public static function isPublicUnicast(string $ip): bool`
- `public static function mappedToIpv4(string $binary): ?string`
- `public static function normalize(string $ip): ?string`
- `public static function toBinary(string $ip): ?string`


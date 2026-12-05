<?php

declare(strict_types=1);

namespace App\Service;

use App\Entity\Service;

/**
 * Detecta a plataforma de um servico pelo nome/categoria.
 * A ordem segue o filtro de js/order-new.js (primeira palavra-chave vence).
 */
final class PlatformCatalog
{
    /** slug => [rotulo, palavra-chave] */
    private const PLATFORMS = [
        'instagram'  => ['Instagram', 'instagram'],
        'tiktok'     => ['TikTok', 'tiktok'],
        'youtube'    => ['YouTube', 'youtube'],
        'facebook'   => ['Facebook', 'facebook'],
        'twitter'    => ['X / Twitter', 'twitter'],
        'telegram'   => ['Telegram', 'telegram'],
        'kwai'       => ['Kwai', 'kwai'],
        'spotify'    => ['Spotify', 'spotify'],
        'threads'    => ['Threads', 'threads'],
        'linkedin'   => ['LinkedIn', 'linkedin'],
        'twitch'     => ['Twitch', 'twitch'],
        'discord'    => ['Discord', 'discord'],
        'whatsapp'   => ['WhatsApp', 'whatsapp'],
        'kick'       => ['Kick', 'kick'],
        'pinterest'  => ['Pinterest', 'pinterest'],
        'soundcloud' => ['SoundCloud', 'soundcloud'],
    ];

    public function has(string $slug): bool
    {
        return isset(self::PLATFORMS[$slug]);
    }

    public function label(string $slug): ?string
    {
        return self::PLATFORMS[$slug][0] ?? null;
    }

    public function platformOf(Service $service): string
    {
        $text = mb_strtolower(($service->getCategory() ?? '') . ' ' . $service->getName());

        foreach (self::PLATFORMS as $slug => [, $keyword]) {
            if (str_contains($text, $keyword)) {
                return $slug;
            }
        }

        if (preg_match('/\bx\b/u', $text) === 1) {
            return 'twitter';
        }

        return 'outros';
    }

    /**
     * @param iterable<Service> $services
     * @return list<Service>
     */
    public function filter(iterable $services, string $slug): array
    {
        $result = [];
        foreach ($services as $service) {
            if ($this->platformOf($service) === $slug) {
                $result[] = $service;
            }
        }

        return $result;
    }

    /**
     * Plataformas que possuem ao menos um servico, na ordem de PLATFORMS.
     *
     * @param iterable<Service> $services
     * @return array<string, string> slug => rotulo
     */
    public function available(iterable $services): array
    {
        $present = [];
        foreach ($services as $service) {
            $present[$this->platformOf($service)] = true;
        }

        $available = [];
        foreach (self::PLATFORMS as $slug => [$label]) {
            if (isset($present[$slug])) {
                $available[$slug] = $label;
            }
        }

        return $available;
    }
}

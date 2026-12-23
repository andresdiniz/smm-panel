<?php

declare(strict_types=1);

namespace App\Twig;

use Twig\Extension\AbstractExtension;
use Twig\TwigFilter;
use Twig\TwigFunction;

/**
 * Traduz as siglas que aparecem nos nomes dos servicos (R30, No Refill, Drop...)
 * para explicacoes em portugues. Siglas que nao estao aqui nao sao explicadas.
 */
final class ServiceTermsExtension extends AbstractExtension
{
    private const FIXED = [
        'No Refill' => [
            'patterns' => ['/\b(?:no[\s-]?refill|sem\s+reposi[cç][aã]o)\b/iu', '/\b(?:NR|SR)\b/u'],
            'label' => 'Sem reposição',
            'meaning' => 'Se a quantidade cair depois da entrega, o serviço não repõe as unidades perdidas.',
        ],
        'Non-drop' => [
            'patterns' => ['/\b(?:non|no)[\s-]?drop\b/i', '/\bsem\s+queda\b/iu'],
            'label' => 'Sem queda esperada',
            'meaning' => 'O fornecedor indica que a quantidade não deve cair depois da entrega. Não é garantia: confira se há reposição.',
        ],
        'Drop' => [
            'patterns' => ['/(?<!non)(?<!non-)(?<!non )(?<!no )(?<!no-)\bdrop\b/i'],
            'label' => 'Pode haver queda',
            'meaning' => 'Queda é a perda de parte das unidades depois da entrega. Veja se o serviço tem reposição.',
        ],
        'Flag off' => [
            'patterns' => ['/\bflag[\s-]?off\b/i'],
            'label' => 'Perfil com a flag desativada',
            'meaning' => 'Para a entrega fluir, a opção de revisão (flag) precisa estar desativada no perfil. Com ela ativa, a entrega costuma ficar bem mais lenta.',
        ],
        'YTB' => [
            'patterns' => ['/\bYTB\b/i'],
            'label' => 'YouTube',
            'meaning' => 'YTB é a abreviação de YouTube.',
        ],
    ];

    public function getFilters(): array
    {
        return [new TwigFilter('service_terms', $this->termsFor(...))];
    }

    public function getFunctions(): array
    {
        return [new TwigFunction('service_glossary', $this->glossary(...))];
    }

    /**
     * @return list<array{code: string, label: string, meaning: string}>
     */
    public function termsFor(?string $name): array
    {
        $name = (string) $name;
        $found = [];

        if (preg_match_all('/\bR\s?(\d{2,3})\b/', $name, $matches) > 0) {
            foreach (array_unique($matches[1]) as $days) {
                $days = (int) $days;
                $found['R' . $days] = [
                    'code' => 'R' . $days,
                    'label' => sprintf('Reposição de %d dias', $days),
                    'meaning' => sprintf('Se a quantidade cair em até %d dias depois da entrega, é possível pedir a reposição.', $days),
                ];
            }
        }

        foreach (self::FIXED as $code => $rule) {
            foreach ($rule['patterns'] as $pattern) {
                if (preg_match($pattern, $name) === 1) {
                    $found[$code] = ['code' => $code, 'label' => $rule['label'], 'meaning' => $rule['meaning']];
                    break;
                }
            }
        }

        return array_values($found);
    }

    /**
     * @return list<array{code: string, label: string, meaning: string}>
     */
    public function glossary(): array
    {
        $entries = [[
            'code' => 'R30, R60, R365',
            'label' => 'Reposição por N dias',
            'meaning' => 'O número depois do R é o prazo, em dias, em que o serviço repõe unidades perdidas depois da entrega. R30 repõe por 30 dias; R365, por um ano.',
        ]];

        foreach (self::FIXED as $code => $rule) {
            $entries[] = ['code' => $code, 'label' => $rule['label'], 'meaning' => $rule['meaning']];
        }

        return $entries;
    }
}

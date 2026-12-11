<?php

declare(strict_types=1);

namespace App\Twig;

use App\Entity\Event;
use Twig\Environment;
use Twig\Extension\AbstractExtension;
use Twig\Extension\CoreExtension;
use Twig\TwigFilter;
use Twig\TwigFunction;

/**
 * L'habillage « affiche » de chaque événement et les dates à la française.
 *
 * Le jeu de couleurs et le motif découlent du slug : chaque événement garde la même affiche
 * d'une page à l'autre, sans rien stocker en base.
 */
final class PosterExtension extends AbstractExtension
{
    private const SCHEMES = ['jaune', 'rose', 'bleu', 'vermillon', 'blanc', 'noir'];
    private const MOTIFS = ['trame', 'cercles', 'bandes', 'damier', 'disque'];

    private const DAYS = ['dim.', 'lun.', 'mar.', 'mer.', 'jeu.', 'ven.', 'sam.'];
    private const MONTHS = ['janv.', 'févr.', 'mars', 'avr.', 'mai', 'juin', 'juil.', 'août', 'sept.', 'oct.', 'nov.', 'déc.'];

    public function getFunctions(): array
    {
        return [new TwigFunction('poster_classes', $this->posterClasses(...))];
    }

    public function getFilters(): array
    {
        return [
            new TwigFilter('date_fr', $this->formatDate(...), ['needs_environment' => true]),
            new TwigFilter('time_fr', $this->formatTime(...), ['needs_environment' => true]),
            new TwigFilter('number_fr', static fn (int $n): string => number_format($n, 0, ',', "\u{202F}")),
        ];
    }

    public function posterClasses(Event $event): string
    {
        $hash = crc32($event->getSlug());

        return sprintf(
            'poster--%s poster--%s',
            self::SCHEMES[$hash % \count(self::SCHEMES)],
            self::MOTIFS[intdiv($hash, \count(self::SCHEMES)) % \count(self::MOTIFS)],
        );
    }

    /** « sam. 25 janv. 2027 » */
    public function formatDate(Environment $twig, \DateTimeInterface $date): string
    {
        $local = $this->local($twig, $date);

        return sprintf(
            '%s %d %s %s',
            self::DAYS[(int) $local->format('w')],
            (int) $local->format('j'),
            self::MONTHS[(int) $local->format('n') - 1],
            $local->format('Y'),
        );
    }

    /** « 21h00 » */
    public function formatTime(Environment $twig, \DateTimeInterface $date): string
    {
        return $this->local($twig, $date)->format('H\hi');
    }

    private function local(Environment $twig, \DateTimeInterface $date): \DateTimeImmutable
    {
        return \DateTimeImmutable::createFromInterface($date)
            ->setTimezone($twig->getExtension(CoreExtension::class)->getTimezone());
    }
}

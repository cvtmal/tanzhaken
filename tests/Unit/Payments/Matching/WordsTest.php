<?php

declare(strict_types=1);

namespace App\Tests\Unit\Payments\Matching;

use App\Payments\Service\Matching\Words;
use App\Payments\Service\Statement\BankText;
use PHPUnit\Framework\TestCase;

final class WordsTest extends TestCase
{
    /**
     * of() writes "ue" as "u", also inside a word where it is no umlaut. An entry of the lists must be
     * spelled like that as well, or it is never found.
     */
    public function test_ue_is_u_everywhere(): void
    {
        self::assertSame(
            ['neu', 'neu', 'neur', 'neus', 'erneurung', 'daurauftrag', 'steur', 'uberweisung'],
            Words::of('neu neue neuer neues Erneuerung Dauerauftrag Steuer Überweisung'),
        );
        foreach (['neue', 'Neuer', 'neues', 'Erneuerung', 'DAUERAUFTRAG', 'Dauerauftragsgutschrift', 'Giroeingang'] as $word) {
            self::assertTrue(Words::isKnown(Words::of($word)[0]), $word);
        }
        self::assertTrue(Words::speakOfSomethingElse(Words::of('Steuer 2026')));
    }

    public function test_the_lists_are_spelled_like_the_words_they_are_compared_with(): void
    {
        foreach ([Words::class, BankText::class] as $class) {
            foreach ((new \ReflectionClass($class))->getConstants() as $name => $list) {
                foreach (\is_array($list) && 'ACCENTS' !== $name ? $list : [] as $word) {
                    self::assertSame([$word], Words::of($word), $class.'::'.$name);
                }
            }
        }
    }
}

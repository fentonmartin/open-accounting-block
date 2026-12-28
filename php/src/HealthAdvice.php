<?php
declare(strict_types=1);

namespace OpenAccountingBlock;

/**
 * Ledger health, part 4 (advisor): turns the findings of Health into words an owner can act on. Writes nothing.
 *
 * Example: an entry has 10.00 on the debit side and 7.00 on the credit side. The advisor says, in English or Indonesian:
 * what is wrong (1 entry does not balance), why it usually happens, what it does to the reports (the difference is about
 * 3.00) and what to do. The check shows a red light, because an unbalanced entry is an error.
 *
 * The wording lives in php/lang/{en,id}/advice.php so an accountant can review it without touching code. Both files hold
 * the same keys; :count and :amount in a text are replaced. A check with no wording yet falls back to the generic text.
 *
 * Lights (per check, from its worst finding): red = error, yellow = warning, blue = info (shown, never counted as a
 * problem). The whole run is green when no check is red or yellow.
 */
final class HealthAdvice
{
    public const LANGUAGES = ['en', 'id'];
    private const LIGHTS = ['error' => 'red', 'warning' => 'yellow', 'info' => 'blue'];
    /** A fix the host can prepare and apply once a person confirms it. */
    private const GUIDED = ['reverse', 'recalculate', 'repost', 'reclassify'];

    /** @var array<string,array<string,mixed>> */
    private static array $texts = [];

    /**
     * @param list<array<string,mixed>> $findings the findings of Health::scan
     * @return array{light:string,summary:string,healthy:bool,counts:array{red:int,yellow:int,blue:int},checks:list<array<string,mixed>>}
     */
    public static function advise(array $findings, string $lang = 'en'): array
    {
        $t = self::texts($lang);
        $groups = [];
        foreach ($findings as $f) {
            $groups[(string) $f['check']][] = $f;
        }
        $counts = ['red' => 0, 'yellow' => 0, 'blue' => 0];
        $checks = [];
        foreach ($groups as $check => $items) {
            $light = 'blue';
            foreach ($items as $f) {
                $l = self::LIGHTS[$f['severity']] ?? 'yellow';
                if ($l === 'red' || ($l === 'yellow' && $light === 'blue')) {
                    $light = $l;
                }
            }
            $counts[$light]++;
            $amount = self::amount($check, $items);
            $params = [':count' => (string) count($items), ':amount' => $amount === null ? '' : self::money($amount, $lang)];
            $fix = (string) $items[0]['fix'];
            $text = fn (string $part): string => strtr($t['checks'][$check][$part] ?? $t['generic'][$part], $params + [':check' => $check]);
            $causes = [];
            foreach ($items as $f) {
                if (isset($f['cause'])) {
                    $causes[$f['cause']] = ($causes[$f['cause']] ?? 0) + 1;
                }
            }
            arsort($causes);
            $checks[] = [
                'check' => $check, 'light' => $light, 'severity' => $items[0]['severity'], 'count' => count($items),
                'amount' => $amount === null ? null : Money::format($amount),
                'title' => $text('title'), 'what' => $text('what'), 'why' => $text('why'), 'impact' => $text('impact'), 'how' => $text('how'),
                'causes' => array_map(fn ($k, $n) => ['key' => $k, 'count' => $n, 'text' => $t['causes'][$k] ?? $k], array_keys($causes), array_values($causes)),
                'fix' => ['type' => $fix, 'label' => $t['fixes'][$fix] ?? $fix, 'guided' => in_array($fix, self::GUIDED, true)],
                'subjects' => array_slice(array_map(fn ($f) => (string) $f['subject'], $items), 0, 10),
            ];
        }
        // Most serious first, then the larger amount; ties keep the order the checks run.
        $rank = ['red' => 0, 'yellow' => 1, 'blue' => 2];
        $order = array_keys($checks);
        usort($order, fn ($a, $b) => [$rank[$checks[$a]['light']], -Money::parse($checks[$a]['amount'] ?? '0'), $a]
            <=> [$rank[$checks[$b]['light']], -Money::parse($checks[$b]['amount'] ?? '0'), $b]);
        $checks = array_map(fn ($i) => $checks[$i], $order);
        $light = $counts['red'] > 0 ? 'red' : ($counts['yellow'] > 0 ? 'yellow' : 'green');
        return ['light' => $light, 'healthy' => $light === 'green', 'counts' => $counts, 'checks' => $checks, 'summary' => $t['summary'][$light]];
    }

    /** The checks that have wording of their own (the same in every language). @return list<string> */
    public static function checks(): array
    {
        return array_keys(self::texts('en')['checks']);
    }

    /** @return array<string,mixed> the wording of a language: summary, checks, fixes, causes, generic */
    public static function texts(string $lang): array
    {
        if (!in_array($lang, self::LANGUAGES, true)) {
            throw new LedgerException('bad_option', "unknown language $lang; use " . implode(' or ', self::LANGUAGES));
        }
        return self::$texts[$lang] ??= require __DIR__ . '/../lang/' . $lang . '/advice.php';
    }

    /** The amount a check puts in doubt, in millionths, when it can be read from the findings; null when it cannot. */
    private static function amount(string $check, array $items): ?int
    {
        $field = ['unbalanced' => null, 'header_posting' => 'balance', 'orphan_posting' => 'left_behind', 'wrong_side' => 'balance',
            'inventory_source' => 'net', 'inventory_gap' => 'difference', 'missing_posting' => 'amount', 'sale_cost_short' => null];
        if (!array_key_exists($check, $field)) {
            return null;
        }
        $sum = 0;
        foreach ($items as $f) {
            $v = match ($check) {
                'unbalanced' => Money::parse($f['debit']) - Money::parse($f['credit']),
                'sale_cost_short' => Money::parse($f['after']) - Money::parse($f['posted']),
                default => Money::parse($f[$field[$check]]),
            };
            $sum = Money::add($sum, abs($v));
        }
        return $sum;
    }

    /** English 1,234.50; Indonesian 1.234,50. */
    private static function money(int $v, string $lang): string
    {
        [$whole, $frac] = explode('.', Money::format($v)) + [1 => '00'];
        $thousand = $lang === 'id' ? '.' : ',';
        $whole = strrev(implode($thousand, str_split(strrev($whole), 3)));
        return $whole . ($lang === 'id' ? ',' : '.') . $frac;
    }
}

<?php
declare(strict_types=1);

namespace App\Command;

use App\Model\Finance\DepositFiguresCheck;
use Cake\Command\Command;
use Cake\Console\Arguments;
use Cake\Console\ConsoleIo;
use Cake\Console\ConsoleOptionParser;
use Cake\Datasource\ConnectionManager;

/**
 * `bin/cake deposit_figures [--property N] [--quiet-days]`
 *
 * Read-only: for each property, every hotel day's Collected, Refunded and Net
 * Collected as the shared calculation gives them now against the calculation
 * before the deposit foundation, then the all-time figures and Outstanding.
 * Prints the old and new figure for each day with money in it, and marks any
 * difference. Changes nothing. Exits 1 if any figure differs, so it can be
 * run on staging and on production before deposits are released: every past
 * day must match to the cent.
 */
class DepositFiguresCommand extends Command
{
    /**
     * @param \Cake\Console\ConsoleOptionParser $parser The parser.
     * @return \Cake\Console\ConsoleOptionParser
     */
    protected function buildOptionParser(ConsoleOptionParser $parser): ConsoleOptionParser
    {
        return $parser
            ->setDescription('Compare past Collected, Refunded and Outstanding before and after deposits (read-only).')
            ->addOption('property', ['help' => 'Only this property id']);
    }

    /**
     * @param \Cake\Console\Arguments $args The arguments.
     * @param \Cake\Console\ConsoleIo $io The console.
     * @return int
     */
    public function execute(Arguments $args, ConsoleIo $io): int
    {
        $only = $args->getOption('property');
        $query = ConnectionManager::get('default')->selectQuery(['id', 'name'], 'properties')->orderBy(['id' => 'ASC']);
        if ($only !== null) {
            $query->where(['id' => (int)$only]);
        }
        $failed = 0;
        foreach ($query->execute()->fetchAll('assoc') as $property) {
            $id = (int)$property['id'];
            $report = (new DepositFiguresCheck($id))->report();
            $io->out(sprintf('property %d: %d day(s) compared', $id, $report['days_compared']));
            foreach ($report['days'] as $r) {
                $io->out(sprintf(
                    'property %d %-10s old: in %12.2f out %12.2f net %12.2f | new: in %12.2f out %12.2f net %12.2f%s',
                    $id,
                    $r['period'],
                    $r['old']['collected'],
                    $r['old']['refunded'],
                    $r['old']['net'],
                    $r['new']['collected'],
                    $r['new']['refunded'],
                    $r['new']['net'],
                    $r['differs'] ? sprintf(
                        '  DIFFERS (deposits in %.2f, out %.2f)',
                        $r['deposits']['in'],
                        $r['deposits']['out'],
                    ) : '',
                ));
            }
            $a = $report['all_time'];
            $o = $report['outstanding'];
            $io->out(sprintf(
                'property %d all time: old net %.2f, new net %.2f%s; outstanding old %.2f (%d), new %.2f (%d)%s',
                $id,
                $a['old']['net'],
                $a['new']['net'],
                $a['differs'] ? ' DIFFERS' : '',
                $o['old']['total'],
                $o['old']['count'],
                $o['new']['total'],
                $o['new']['count'],
                $o['differs'] ? ' DIFFERS' : '',
            ));
            $io->out(sprintf(
                'property %d: %s (%d day(s) differ)',
                $id,
                $report['holds'] ? 'every figure matches' : 'DIFFERENCES FOUND',
                $report['differences'],
            ));
            $failed += $report['holds'] ? 0 : 1;
        }

        return $failed === 0 ? static::CODE_SUCCESS : static::CODE_ERROR;
    }
}

<?php
declare(strict_types=1);

namespace App\Command;

use App\Time\OvertimeExpiry;
use Cake\Command\Command;
use Cake\Console\Arguments;
use Cake\Console\ConsoleIo;
use Cake\Console\ConsoleOptionParser;

/**
 * `bin/cake overtime_expire [--dry-run] [--property N]`
 *
 * Ends pending overtime requests past their property's filing window (Staff,
 * OT3): each becomes `expired`, recorded by the system. Safe to run any
 * number of times a day.
 */
class OvertimeExpireCommand extends Command
{
    /**
     * @param \Cake\Console\ConsoleOptionParser $parser The parser.
     * @return \Cake\Console\ConsoleOptionParser
     */
    protected function buildOptionParser(ConsoleOptionParser $parser): ConsoleOptionParser
    {
        return $parser
            ->setDescription('Expire pending overtime requests past the filing window.')
            ->addOption('dry-run', ['boolean' => true, 'help' => 'Count what would expire; change nothing'])
            ->addOption('property', ['help' => 'Only this property id']);
    }

    /**
     * @param \Cake\Console\Arguments $args The arguments.
     * @param \Cake\Console\ConsoleIo $io The console.
     * @return int
     */
    public function execute(Arguments $args, ConsoleIo $io): int
    {
        $property = $args->getOption('property');
        $dry = (bool)$args->getOption('dry-run');
        $result = OvertimeExpiry::run($property !== null ? (int)$property : null, $dry);
        $io->out(sprintf(
            'overtime_expire: %d pending checked, %d %s',
            $result['checked'],
            $result['expired'],
            $dry ? 'would expire' : 'expired',
        ));

        return static::CODE_SUCCESS;
    }
}

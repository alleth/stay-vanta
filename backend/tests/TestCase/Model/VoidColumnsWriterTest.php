<?php
declare(strict_types=1);

namespace App\Test\TestCase\Model;

use Cake\TestSuite\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;

/**
 * Void & Reissue VN14: one writer for the settled row. The void columns of an invoice are written only
 * by InvoicesTable (voidAndReplace, and settle for the overhang of a replacement); a second writer fails here.
 * Catches ->set('col', ...), ->set([... 'col' => ...]), patch/newEntity/patchEntity/updateAll arrays and
 * property writes (->col = ...).
 */
class VoidColumnsWriterTest extends TestCase
{
    private const COLUMNS = 'voided_at|voided_by_request_id|replaced_by_invoice_id|replaces_invoice_id'
        . '|si_cancelled_at|or_cancelled_at|credit_overhang';

    public function testOnlyInvoicesTableWritesTheVoidColumns(): void
    {
        $columns = self::COLUMNS;
        $patterns = [
            "/->set\\(\\s*'(?:$columns)'/",
            "/->set\\(\\s*\\[[^\\]]*'(?:$columns)'\\s*=>/s",
            "/(?:->patch|->newEntity|->patchEntity|->updateAll|->insert|->update)\\([^;]*?'(?:$columns)'\\s*=>/s",
            "/->(?:$columns)\\s*=[^=>]/",
        ];
        $found = [];
        $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator(APP));
        foreach ($files as $file) {
            if ($file->getExtension() !== 'php') {
                continue;
            }
            $relative = str_replace(DS, '/', substr($file->getPathname(), strlen(APP)));
            $source = (string)file_get_contents($file->getPathname());
            // Time keeping has its own `voided_at` (a voided break); only files about breaks are exempt.
            $isBreaks = stripos($source, 'time_breaks') !== false || stripos($source, 'TimeBreak') !== false;
            if ($relative === 'Model/Table/InvoicesTable.php' || $isBreaks) {
                continue;
            }
            foreach ($patterns as $pattern) {
                if (preg_match($pattern, $source)) {
                    $found[] = $relative;
                    break;
                }
            }
        }
        $this->assertSame([], $found, 'Only InvoicesTable may write the void columns of an invoice.');
    }
}

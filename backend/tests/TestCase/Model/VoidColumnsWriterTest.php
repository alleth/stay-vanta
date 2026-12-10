<?php
declare(strict_types=1);

namespace App\Test\TestCase\Model;

use Cake\TestSuite\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;

/**
 * Void & Reissue VN14: one writer for the settled row. The void columns of an invoice are written only
 * by InvoicesTable (voidAndReplace, and settle for the overhang of a replacement); a second writer fails here.
 */
class VoidColumnsWriterTest extends TestCase
{
    public function testOnlyInvoicesTableWritesTheVoidColumns(): void
    {
        $columns = 'voided_at|voided_by_request_id|replaced_by_invoice_id|replaces_invoice_id|si_cancelled_at'
            . '|or_cancelled_at|credit_overhang';
        $write = "/(->set\(\s*|->patch\(\[[^\]]*|updateAll\(\[[^\]]*)'(?:$columns)'(?:,|\s*=>)/";
        $found = [];
        $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator(APP));
        foreach ($files as $file) {
            if ($file->getExtension() !== 'php') {
                continue;
            }
            $relative = str_replace(DS, '/', substr($file->getPathname(), strlen(APP)));
            // Time keeping has its own `voided_at` (a voided break), unrelated to invoices.
            $unrelated = str_contains($relative, 'Time') && !str_contains($relative, 'Invoice');
            if ($relative === 'Model/Table/InvoicesTable.php' || $unrelated) {
                continue;
            }
            if (preg_match($write, (string)file_get_contents($file->getPathname()))) {
                $found[] = $relative;
            }
        }
        $this->assertSame([], $found, 'Only InvoicesTable may write the void columns of an invoice.');
    }
}

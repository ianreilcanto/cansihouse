<?php

namespace App\Services;

use App\Contracts\PrinterTransport;
use RuntimeException;

class WindowsSerialPrinter implements PrinterTransport
{
    public function write(string $port, string $document): void
    {
        if (PHP_OS_FAMILY !== 'Windows') {
            throw new RuntimeException('Windows serial printing is only available when Laravel runs on Windows.');
        }

        $handle = @fopen($port, 'wb');
        if ($handle === false) {
            throw new RuntimeException('The configured COM port could not be opened.');
        }

        try {
            $length = strlen($document);
            $written = 0;
            while ($written < $length) {
                $count = fwrite($handle, substr($document, $written));
                if ($count === false || $count === 0) {
                    throw new RuntimeException('The printer document could not be written to the COM port.');
                }
                $written += $count;
            }
            if (! fflush($handle)) {
                throw new RuntimeException('The printer document could not be flushed to the COM port.');
            }
        } finally {
            fclose($handle);
        }
    }

}

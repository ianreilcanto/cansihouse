<?php

namespace App\Contracts;

interface PrinterTransport
{
    public function write(string $port, string $document): void;
}

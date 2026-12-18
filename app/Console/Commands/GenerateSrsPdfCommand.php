<?php

namespace App\Console\Commands;

use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\File;

class GenerateSrsPdfCommand extends Command
{
    protected $signature = 'docs:generate-srs-pdf';

    protected $description = 'Generate the Software Requirements Specification (SRS) PDF into docs/SRS-Laravel-BackupServer.pdf';

    public function handle(): int
    {
        File::ensureDirectoryExists(base_path('docs'));

        $pdf = Pdf::loadView('docs.srs-pdf')->setPaper('a4', 'portrait');
        $outputPath = base_path('docs/SRS-Laravel-BackupServer.pdf');
        $pdf->save($outputPath);

        $this->info("SRS PDF generated successfully at: {$outputPath}");

        return self::SUCCESS;
    }
}

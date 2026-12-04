<?php

namespace App\Support;

use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;
use Throwable;

class VistaPreviaWord
{
    public function pdf(string $archivo): StreamedResponse
    {
        $binario = (new ExecutableFinder())->find('soffice');
        abort_unless($binario, 422, 'La vista previa de Word requiere LibreOffice Writer en el servidor.');

        $directorio = storage_path('app/vistas-previas/'.Str::uuid());
        $perfil = $directorio.'/perfil';
        $segmentos = explode('/', ltrim(str_replace('\\', '/', $perfil), '/'));
        $uriPerfil = 'file:///'.str_replace('%3A', ':', implode('/', array_map('rawurlencode', $segmentos)));
        $pdf = $directorio.'/'.pathinfo($archivo, PATHINFO_FILENAME).'.pdf';

        try {
            File::ensureDirectoryExists($perfil.'/user', 0700);
            $config = <<<'XML'
                <?xml version="1.0" encoding="UTF-8"?>
                <oor:items xmlns:oor="http://openoffice.org/2001/registry">
                  <item oor:path="/org.openoffice.Office.Common/Security/Scripting">
                    <prop oor:name="MacroSecurityLevel" oor:op="fuse"><value>3</value></prop>
                    <prop oor:name="DisableMacrosExecution" oor:op="fuse"><value>true</value></prop>
                    <prop oor:name="DisableActiveContent" oor:op="fuse"><value>true</value></prop>
                    <prop oor:name="BlockUntrustedRefererLinks" oor:op="fuse"><value>true</value></prop>
                  </item>
                </oor:items>
                XML;
            if (File::put($perfil.'/user/registrymodifications.xcu', $config) === false) {
                throw new \RuntimeException('No se pudo crear el perfil para el visor.');
            }

            $proceso = new Process([
                $binario,
                '-env:UserInstallation='.$uriPerfil,
                '--headless',
                '--convert-to',
                'pdf:writer_pdf_Export',
                '--outdir',
                $directorio,
                $archivo,
            ]);
            $proceso->setTimeout(15)->mustRun();
            clearstatcache(true, $pdf);
            if (! is_file($pdf) || filesize($pdf) === 0) {
                throw new \RuntimeException('LibreOffice no generó el PDF.');
            }
        } catch (Throwable $exception) {
            File::deleteDirectory($directorio);
            Log::warning('ventas.notaFactura.vistaPreviaWordFallida', ['exception_type' => $exception::class]);
            abort(422, 'No se pudo mostrar la vista previa de este archivo Word.');
        }

        return response()->stream(static function () use ($directorio, $pdf): void {
            try {
                readfile($pdf);
            } finally {
                File::deleteDirectory($directorio);
            }
        }, 200, ['Content-Type' => 'application/pdf', 'Cache-Control' => 'private, no-store']);
    }
}

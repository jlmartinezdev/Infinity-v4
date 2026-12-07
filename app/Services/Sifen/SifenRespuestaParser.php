<?php

namespace App\Services\Sifen;

class SifenRespuestaParser
{
    private const NS_SIFEN = 'http://ekuatia.set.gov.py/sifen/xsd';

    /**
     * @return array{
     *   codigo: ?string,
     *   mensaje: ?string,
     *   estado: ?string,
     *   cdc: ?string,
     *   protocolo: ?string,
     *   aprobado: bool,
     *   detalles: array<int, array{codigo: ?string, mensaje: ?string}>,
     *   raw: string,
     * }
     */
    public function parsear(string $xmlRespuesta): array
    {
        $resultado = [
            'codigo' => null,
            'mensaje' => null,
            'estado' => null,
            'cdc' => null,
            'protocolo' => null,
            'aprobado' => false,
            'detalles' => [],
            'raw' => $xmlRespuesta,
        ];

        $xmlRespuesta = trim($xmlRespuesta);
        if ($xmlRespuesta === '') {
            $resultado['mensaje'] = 'Respuesta vacía de SIFEN.';

            return $resultado;
        }

        $dom = new \DOMDocument;
        if (! @$dom->loadXML($xmlRespuesta)) {
            $resultado['mensaje'] = 'La respuesta de SIFEN no es XML válido: '.$this->resumirTexto($xmlRespuesta);

            return $resultado;
        }

        $xpath = new \DOMXPath($dom);
        $xpath->registerNamespace('s', self::NS_SIFEN);

        $faultText = $this->xpathTexto($xpath, '//*[local-name()="Fault"]//*[local-name()="Text"]')
            ?? $this->xpathTexto($xpath, '//*[local-name()="faultstring"]');

        if ($faultText) {
            $resultado['mensaje'] = 'SOAP Fault: '.$faultText;

            return $resultado;
        }

        $resultado['estado'] = $this->xpathTexto($xpath, '//*[local-name()="dEstRes"]');
        $resultado['protocolo'] = $this->xpathTexto($xpath, '//*[local-name()="dProtAut"]');
        $resultado['cdc'] = $this->xpathTexto($xpath, '//*[local-name()="rProtDe"]/*[local-name()="Id"]')
            ?? $this->xpathTexto($xpath, '//*[local-name()="DE"]/@Id');

        foreach ($xpath->query('//*[local-name()="gResProc"]') as $grupo) {
            if (! $grupo instanceof \DOMElement) {
                continue;
            }

            $detalle = [
                'codigo' => $this->textoHijo($grupo, 'dCodRes'),
                'mensaje' => $this->textoHijo($grupo, 'dMsgRes'),
            ];

            if ($detalle['codigo'] || $detalle['mensaje']) {
                $resultado['detalles'][] = $detalle;
            }
        }

        if ($resultado['detalles'] === []) {
            $codigoSueltos = $this->xpathTodos($xpath, '//*[local-name()="dCodRes"]');
            $mensajeSueltos = $this->xpathTodos($xpath, '//*[local-name()="dMsgRes"]');

            foreach ($codigoSueltos as $i => $codigo) {
                $resultado['detalles'][] = [
                    'codigo' => $codigo,
                    'mensaje' => $mensajeSueltos[$i] ?? null,
                ];
            }
        }

        if ($resultado['detalles'] !== []) {
            $resultado['codigo'] = $resultado['detalles'][0]['codigo'];
            $partes = [];
            foreach ($resultado['detalles'] as $detalle) {
                $mensaje = trim((string) ($detalle['mensaje'] ?? ''));
                if ($mensaje === '') {
                    continue;
                }
                if ($detalle['codigo'] && str_starts_with($mensaje, '['.$detalle['codigo'].']')) {
                    $partes[] = $mensaje;
                } else {
                    $partes[] = trim(($detalle['codigo'] ? '['.$detalle['codigo'].'] ' : '').$mensaje);
                }
            }
            $resultado['mensaje'] = $partes !== [] ? implode(' · ', $partes) : null;
        }

        if (! $resultado['mensaje']) {
            $resultado['mensaje'] = $this->xpathTexto($xpath, '//*[local-name()="dMsgRes"]');
        }

        if (! $resultado['codigo']) {
            $resultado['codigo'] = $this->xpathTexto($xpath, '//*[local-name()="dCodRes"]');
        }

        $estado = strtolower((string) $resultado['estado']);
        $codigos = array_filter(array_column($resultado['detalles'], 'codigo'));

        $resultado['aprobado'] = in_array('0260', $codigos, true)
            || in_array('0261', $codigos, true)
            || ($resultado['codigo'] && in_array($resultado['codigo'], ['0260', '0261'], true))
            || str_contains($estado, 'aprobado');

        if (! $resultado['aprobado'] && ! $resultado['mensaje']) {
            $resultado['mensaje'] = $this->resumirTexto($xmlRespuesta);
        }

        return $resultado;
    }

    /**
     * @return array{
     *   codigo: ?string,
     *   mensaje: ?string,
     *   protocolo_lote: ?string,
     *   aceptado: bool,
     *   raw: string,
     * }
     */
    public function parsearRecepcionLote(string $xmlRespuesta): array
    {
        $resultado = [
            'codigo' => null,
            'mensaje' => null,
            'protocolo_lote' => null,
            'aceptado' => false,
            'raw' => $xmlRespuesta,
        ];

        $xmlRespuesta = trim($xmlRespuesta);
        if ($xmlRespuesta === '') {
            $resultado['mensaje'] = 'Respuesta vacía de recepción de lote SIFEN.';

            return $resultado;
        }

        $dom = new \DOMDocument;
        if (! @$dom->loadXML($xmlRespuesta)) {
            $resultado['mensaje'] = 'La respuesta de lote no es XML válido: '.$this->resumirTexto($xmlRespuesta);

            return $resultado;
        }

        $xpath = new \DOMXPath($dom);
        $resultado['codigo'] = $this->xpathTexto($xpath, '//*[local-name()="dCodRes"]');
        $resultado['mensaje'] = $this->xpathTexto($xpath, '//*[local-name()="dMsgRes"]');
        $resultado['protocolo_lote'] = $this->xpathTexto($xpath, '//*[local-name()="dProtConsLote"]');
        $resultado['aceptado'] = $resultado['codigo'] === '0300' && filled($resultado['protocolo_lote']);

        if (! $resultado['aceptado'] && ! $resultado['mensaje']) {
            $resultado['mensaje'] = $this->resumirTexto($xmlRespuesta);
        }

        return $resultado;
    }

    /**
     * @return array{
     *   codigo: ?string,
     *   mensaje: ?string,
     *   estado: ?string,
     *   cdc: ?string,
     *   protocolo: ?string,
     *   aprobado: bool,
     *   en_proceso: bool,
     *   lote_inexistente: bool,
     *   detalles: array<int, array{codigo: ?string, mensaje: ?string}>,
     *   raw: string,
     * }
     */
    public function parsearResultadoLote(string $xmlRespuesta, ?string $cdcEsperado = null): array
    {
        $base = $this->parsear($xmlRespuesta);
        $base['en_proceso'] = false;
        $base['lote_inexistente'] = false;

        $dom = new \DOMDocument;
        if (! @$dom->loadXML(trim($xmlRespuesta))) {
            return $base;
        }

        $xpath = new \DOMXPath($dom);
        $codLote = $this->xpathTexto($xpath, '//*[local-name()="dCodResLot"]')
            ?? $this->xpathTexto($xpath, '//*[local-name()="dCodRes"]');
        $msgLote = $this->xpathTexto($xpath, '//*[local-name()="dMsgResLot"]')
            ?? $this->xpathTexto($xpath, '//*[local-name()="dMsgRes"]');

        if ($codLote === '0361') {
            $base['en_proceso'] = true;
            $base['aprobado'] = false;
            $base['codigo'] = $codLote;
            $base['mensaje'] = $msgLote ?? 'Lote en procesamiento';

            return $base;
        }

        if ($codLote === '0360') {
            $base['lote_inexistente'] = true;
            $base['aprobado'] = false;
            $base['codigo'] = $codLote;
            $base['mensaje'] = $msgLote ?? 'Número de lote inexistente';

            return $base;
        }

        // El lote solo se puede consultar 48 h. El DE se resuelve después por CDC.
        if ($codLote === '0364') {
            $base['aprobado'] = false;
            $base['en_proceso'] = false;
            $base['codigo'] = '0364';
            $base['mensaje'] = $msgLote ?? 'La consulta del lote superó las 48 horas.';

            return $base;
        }

        // 0362 u otros: buscar protocolo del DE (por CDC si se indica).
        if ($cdcEsperado) {
            $prot = $xpath->query(
                '//*[local-name()="rProtDe" and (@Id="'.$cdcEsperado.'" or *[local-name()="Id"]="'.$cdcEsperado.'")]'
            );
            if ($prot !== false && $prot->length > 0) {
                $fragmento = $dom->saveXML($prot->item(0));
                if (is_string($fragmento) && $fragmento !== '') {
                    $parcial = $this->parsear('<?xml version="1.0"?><root>'.$fragmento.'</root>');
                    $parcial['raw'] = $xmlRespuesta;
                    $parcial['en_proceso'] = false;
                    $parcial['lote_inexistente'] = false;

                    return $parcial;
                }
            }
        }

        $base['codigo'] = $base['codigo'] ?: $codLote;
        $base['mensaje'] = $base['mensaje'] ?: $msgLote;

        return $base;
    }

    /**
     * Respuesta de WS Consulta DE (rEnviConsDe).
     *
     * @return array{
     *   codigo: ?string,
     *   mensaje: ?string,
     *   estado: ?string,
     *   cdc: ?string,
     *   protocolo: ?string,
     *   aprobado: bool,
     *   en_proceso: bool,
     *   lote_inexistente: bool,
     *   detalles: array<int, array{codigo: ?string, mensaje: ?string}>,
     *   raw: string,
     * }
     */
    public function parsearConsultaDe(string $xmlRespuesta): array
    {
        $base = $this->parsear($xmlRespuesta);
        $base['en_proceso'] = false;
        $base['lote_inexistente'] = false;

        $dom = new \DOMDocument;
        if (! @$dom->loadXML(trim($xmlRespuesta))) {
            return $base;
        }

        $xpath = new \DOMXPath($dom);
        $codigos = $this->xpathTodos($xpath, '//*[local-name()="dCodRes"]');
        $contenido = $this->xpathTexto($xpath, '//*[local-name()="xContenDE"]');
        $interno = null;

        if ($contenido) {
            $decodificado = base64_decode($contenido, true);
            $xmlInterno = is_string($decodificado) && str_contains($decodificado, '<')
                ? $decodificado
                : $contenido;
            $xmlInterno = html_entity_decode($xmlInterno, ENT_QUOTES | ENT_XML1, 'UTF-8');

            if (str_contains($xmlInterno, '<')) {
                $interno = $this->parsear($xmlInterno);
            }
        }

        // 0422: el DE existe y está aprobado. El lote ya no hace falta.
        if (in_array('0422', $codigos, true) || ($interno['aprobado'] ?? false)) {
            $base['aprobado'] = true;
            $base['en_proceso'] = false;
            $base['codigo'] = ($interno['aprobado'] ?? false) && filled($interno['codigo'] ?? null)
                ? $interno['codigo']
                : '0422';
            $base['mensaje'] = $this->xpathTexto($xpath, '//*[local-name()="dMsgRes"]') ?: 'CDC encontrado';
            $base['estado'] = $interno['estado'] ?? 'Aprobado';
            $base['protocolo'] = $interno['protocolo'] ?? $base['protocolo'];
            $base['fecha_proceso'] = $this->xpathTexto($xpath, '//*[local-name()="dFecProc"]');

            return $base;
        }

        if (in_array('0420', $codigos, true)) {
            $base['aprobado'] = false;
            $base['codigo'] = '0420';
            $base['mensaje'] = $this->xpathTexto($xpath, '//*[local-name()="dMsgRes"]')
                ?? 'CDC inexistente en SIFEN';
        }

        return $base;
    }

    /**
     * @return array{
     *   codigo: ?string,
     *   mensaje: ?string,
     *   estado: ?string,
     *   aprobado: bool,
     *   ya_cancelado: bool,
     *   raw: string,
     * }
     */
    public function parsearEvento(string $xmlRespuesta): array
    {
        $base = $this->parsear($xmlRespuesta);
        $mensaje = mb_strtolower((string) ($base['mensaje'] ?? ''));
        $codigos = array_filter(array_column($base['detalles'], 'codigo'));
        if ($base['codigo']) {
            $codigos[] = $base['codigo'];
        }

        $yaCancelado = str_contains($mensaje, 'ya se encuentra cancelad')
            || str_contains($mensaje, 'ya cancelad')
            || in_array('0611', $codigos, true);

        $aprobado = $yaCancelado
            || $base['aprobado']
            || in_array('0600', $codigos, true)
            || in_array('0640', $codigos, true)
            || in_array('0641', $codigos, true)
            || in_array('0620', $codigos, true);

        return [
            'codigo' => $base['codigo'],
            'mensaje' => $base['mensaje'],
            'estado' => $base['estado'],
            'aprobado' => $aprobado,
            'ya_cancelado' => $yaCancelado,
            'raw' => $xmlRespuesta,
        ];
    }

    private function xpathTexto(\DOMXPath $xpath, string $query): ?string
    {
        $nodes = $xpath->query($query);
        if ($nodes === false || $nodes->length === 0) {
            return null;
        }

        $valor = trim($nodes->item(0)?->textContent ?? '');

        return $valor !== '' ? $valor : null;
    }

    /**
     * @return array<int, string>
     */
    private function xpathTodos(\DOMXPath $xpath, string $query): array
    {
        $nodes = $xpath->query($query);
        if ($nodes === false || $nodes->length === 0) {
            return [];
        }

        $valores = [];
        foreach ($nodes as $node) {
            $texto = trim($node->textContent ?? '');
            if ($texto !== '') {
                $valores[] = $texto;
            }
        }

        return $valores;
    }

    private function textoHijo(\DOMElement $parent, string $localName): ?string
    {
        foreach ($parent->childNodes as $child) {
            if ($child instanceof \DOMElement && $child->localName === $localName) {
                $texto = trim($child->textContent ?? '');

                return $texto !== '' ? $texto : null;
            }
        }

        return null;
    }

    private function resumirTexto(string $texto): string
    {
        $limpio = trim(strip_tags($texto));
        $limpio = preg_replace('/\s+/', ' ', $limpio) ?? $limpio;

        return mb_substr($limpio, 0, 400).(mb_strlen($limpio) > 400 ? '…' : '');
    }
}

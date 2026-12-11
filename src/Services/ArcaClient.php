<?php
declare(strict_types=1);

namespace App\Services;

use App\Core\Database;
use App\Core\Logger;
use App\Core\Security;
use RuntimeException;
use SoapClient;
use SimpleXMLElement;

/**
 * Cliente nativo PHP multi-empresa para ARCA (ex-AFIP):
 * Cada empresa (company_id) usa sus propios certificados, credenciales, punto de venta y caché WSAA.
 */
final class ArcaClient
{
    private const ENDPOINTS = [
        'homologacion' => [
            'wsaa'   => 'https://wsaahomo.afip.gov.ar/ws/services/LoginCms?WSDL',
            'wsfe'   => 'https://wswhomo.afip.gov.ar/wsfev1/service.asmx?WSDL',
            'padron' => 'https://awshomo.afip.gov.ar/sr-padron/webservices/personaServiceA5?WSDL',
        ],
        'produccion' => [
            'wsaa'   => 'https://wsaa.afip.gov.ar/ws/services/LoginCms?WSDL',
            'wsfe'   => 'https://servicios1.afip.gov.ar/wsfev1/service.asmx?WSDL',
            'padron' => 'https://aws.afip.gov.ar/sr-padron/webservices/personaServiceA5?WSDL',
        ],
    ];

    private array $company;

    public function __construct(array $company)
    {
        $this->company = $company;
    }

    public function companyId(): int
    {
        return (int)$this->company['id'];
    }

    public function mode(): string
    {
        return (string)($this->company['arca_mode'] ?? 'simulacion');
    }

    public function resolveCbteTipo(int $receptorIvaId): int
    {
        if (($this->company['emisor_condicion_iva'] ?? 'RI') === 'MONOTRIBUTO') {
            return 11;
        }
        return in_array($receptorIvaId, [1, 6], true) ? 1 : 6;
    }

    public static function cbteTipoLabel(int $cbteTipo): string
    {
        return match ($cbteTipo) {
            1 => 'Factura A',
            3 => 'Nota de Crédito A',
            6 => 'Factura B',
            8 => 'Nota de Crédito B',
            11 => 'Factura C',
            13 => 'Nota de Crédito C',
            default => 'Comprobante ' . $cbteTipo,
        };
    }

    public static function cbteLetter(int $cbteTipo): string
    {
        return match ($cbteTipo) {
            1, 3 => 'A',
            6, 8 => 'B',
            11, 13 => 'C',
            default => 'X',
        };
    }

    public static function buildQrUrl(array $inv, string $emisorCuit): string
    {
        $payload = [
            'ver'        => 1,
            'fecha'      => (string)$inv['fecha_emision'],
            'cuit'       => (int)Security::normalizeCuit($emisorCuit),
            'ptoVta'     => (int)$inv['pto_vta'],
            'tipoCmp'    => (int)$inv['cbte_tipo'],
            'nroCmp'     => (int)$inv['cbte_nro'],
            'importe'    => round((float)$inv['imp_total'], 2),
            'moneda'     => 'PES',
            'ctz'        => 1,
            'tipoDocRec' => 80,
            'nroDocRec'  => (int)Security::normalizeCuit((string)$inv['receptor_cuit']),
            'tipoCodAut' => 'E',
            'codAut'     => (int)$inv['cae'],
        ];
        $b64 = base64_encode((string)json_encode($payload, JSON_UNESCAPED_SLASHES));
        return 'https://www.afip.gob.ar/fe/qr/?p=' . rawurlencode($b64);
    }

    /** @return array{ok: bool, message: string} */
    public function testConnection(): array
    {
        $mode = $this->mode();
        if ($mode === 'simulacion') {
            return [
                'ok' => true,
                'message' => 'Modo Simulación activo para ' . $this->company['emisor_razon_social'] . '. Podés emitir comprobantes de prueba, generar PDFs con QR y probar envíos de correo sin enviar datos reales a ARCA.',
            ];
        }

        try {
            $ta = $this->getTa('wsfe');
            $wsfe = $this->soapClient(self::ENDPOINTS[$mode]['wsfe']);
            $dummy = $wsfe->FEDummy();
            $ptoVta = (int)($this->company['arca_pto_vta'] ?? 2);
            $cbteTipo = ($this->company['emisor_condicion_iva'] ?? 'RI') === 'MONOTRIBUTO' ? 11 : 1;
            $ult = $this->getUltimoAutorizado($wsfe, $ta, $ptoVta, $cbteTipo);

            return [
                'ok' => true,
                'message' => sprintf(
                    'Conexión exitosa con ARCA (%s) para %s. AppServer: %s · DbServer: %s · Último %s PV %04d: N° %d.',
                    strtoupper($mode),
                    $this->company['emisor_razon_social'],
                    $dummy->FEDummyResult->AppServer ?? 'OK',
                    $dummy->FEDummyResult->DbServer ?? 'OK',
                    self::cbteTipoLabel($cbteTipo),
                    $ptoVta,
                    $ult
                ),
            ];
        } catch (\Throwable $e) {
            Logger::error('ARCA testConnection error: ' . $e->getMessage(), ['company_id' => $this->companyId(), 'mode' => $mode]);
            return [
                'ok' => false,
                'message' => 'Error al conectar con ARCA (' . $mode . '): ' . $e->getMessage(),
            ];
        }
    }

    /** @return array{cbte_nro: int, cae: string, cae_vto: string, qr_url: string, raw: array} */
    public function emitInvoice(array $req): array
    {
        $mode = $this->mode();
        $emisorCuit = Security::normalizeCuit((string)($this->company['emisor_cuit'] ?? ''));
        if ($mode !== 'simulacion' && !Security::isValidCuit($emisorCuit)) {
            throw new RuntimeException('Configurá un CUIT emisor válido en Ajustes de la empresa antes de emitir en ARCA.');
        }
        if ($emisorCuit === '') {
            $emisorCuit = '20000000001';
        }

        $ptoVta = (int)$req['pto_vta'];
        $cbteTipo = (int)$req['cbte_tipo'];

        if ($mode === 'simulacion') {
            $pdo = Database::pdo();
            $stmt = $pdo->prepare(
                'SELECT COALESCE(MAX(cbte_nro), 0) FROM invoices WHERE company_id = ? AND arca_mode = "simulacion" AND pto_vta = ? AND cbte_tipo = ?'
            );
            $stmt->execute([$this->companyId(), $ptoVta, $cbteTipo]);
            $nextNro = ((int)$stmt->fetchColumn()) + 1;
            $cae = '99' . str_pad((string)random_int(100000000000, 999999999999), 12, '0', STR_PAD_LEFT);
            $caeVto = date('Y-m-d', strtotime('+10 days'));
            $qrUrl = self::buildQrUrl([
                'fecha_emision' => $req['fecha_emision'],
                'pto_vta'       => $ptoVta,
                'cbte_tipo'     => $cbteTipo,
                'cbte_nro'      => $nextNro,
                'imp_total'     => $req['imp_total'],
                'receptor_cuit' => $req['receptor_cuit'],
                'cae'           => $cae,
            ], $emisorCuit);

            return [
                'cbte_nro' => $nextNro,
                'cae'      => $cae,
                'cae_vto'  => $caeVto,
                'qr_url'   => $qrUrl,
                'raw'      => ['mode' => 'simulacion', 'resultado' => 'A', 'cae' => $cae],
            ];
        }

        $ta = $this->getTa('wsfe');
        $wsfe = $this->soapClient(self::ENDPOINTS[$mode]['wsfe']);
        $ultimo = $this->getUltimoAutorizado($wsfe, $ta, $ptoVta, $cbteTipo);
        $nextNro = $ultimo + 1;

        $concepto = (int)$req['concepto'];
        $cbteFch = str_replace('-', '', (string)$req['fecha_emision']);

        $det = [
            'Concepto'               => $concepto,
            'DocTipo'                => 80,
            'DocNro'                 => (int)Security::normalizeCuit((string)$req['receptor_cuit']),
            'CbteDesde'              => $nextNro,
            'CbteHasta'              => $nextNro,
            'CbteFch'                => $cbteFch,
            'ImpTotal'               => round((float)$req['imp_total'], 2),
            'ImpTotConc'             => 0.00,
            'ImpNeto'                => round((float)$req['imp_neto'], 2),
            'ImpOpEx'                => 0.00,
            'ImpTrib'                => 0.00,
            'ImpIVA'                 => round((float)$req['imp_iva'], 2),
            'MonId'                  => 'PES',
            'MonCotiz'               => 1,
            'CondicionIVAReceptorId' => (int)$req['receptor_condicion_iva_id'],
        ];

        if ($concepto === 2 || $concepto === 3) {
            $det['FchServDesde'] = str_replace('-', '', (string)($req['fch_serv_desde'] ?: $req['fecha_emision']));
            $det['FchServHasta'] = str_replace('-', '', (string)($req['fch_serv_hasta'] ?: $req['fecha_emision']));
            $det['FchVtoPago']   = str_replace('-', '', (string)($req['fch_vto_pago'] ?: $req['fecha_emision']));
        }

        if (!in_array($cbteTipo, [11, 13], true) && !empty($req['iva_breakdown'])) {
            $ivaItems = [];
            foreach ($req['iva_breakdown'] as $ivaRow) {
                $ivaItems[] = [
                    'Id'      => (int)$ivaRow['id'],
                    'BaseImp' => round((float)$ivaRow['base'], 2),
                    'Importe' => round((float)$ivaRow['importe'], 2),
                ];
            }
            $det['Iva'] = ['AlicIva' => $ivaItems];
        }

        $response = $wsfe->FECAESolicitar([
            'Auth' => [
                'Token' => $ta['token'],
                'Sign'  => $ta['sign'],
                'Cuit'  => (int)$emisorCuit,
            ],
            'FeCAEReq' => [
                'FeCabReq' => [
                    'CantReg'  => 1,
                    'PtoVta'   => $ptoVta,
                    'CbteTipo' => $cbteTipo,
                ],
                'FeDetReq' => [
                    'FECAEDetRequest' => $det,
                ],
            ],
        ]);

        $res = $response->FECAESolicitarResult ?? null;
        if (!$res) {
            throw new RuntimeException('Respuesta vacía de ARCA WSFEv1.');
        }

        $detResp = $res->FeDetResp->FECAEDetResponse ?? null;
        if (is_array($detResp)) {
            $detResp = $detResp[0];
        }

        if (($detResp->Resultado ?? 'R') !== 'A') {
            $errs = [];
            if (!empty($res->Errors->Err)) {
                $list = is_array($res->Errors->Err) ? $res->Errors->Err : [$res->Errors->Err];
                foreach ($list as $er) {
                    $errs[] = '[' . ($er->Code ?? '') . '] ' . ($er->Msg ?? '');
                }
            }
            if (!empty($detResp->Observaciones->Obs)) {
                $list = is_array($detResp->Observaciones->Obs) ? $detResp->Observaciones->Obs : [$detResp->Observaciones->Obs];
                foreach ($list as $ob) {
                    $errs[] = '[' . ($ob->Code ?? '') . '] ' . ($ob->Msg ?? '');
                }
            }
            throw new RuntimeException('ARCA rechazó el comprobante: ' . ($errs ? implode(' | ', $errs) : 'Motivo no informado'));
        }

        $cae = (string)$detResp->CAE;
        $rawVto = (string)$detResp->CAEFchVto;
        $caeVto = strlen($rawVto) === 8
            ? substr($rawVto, 0, 4) . '-' . substr($rawVto, 4, 2) . '-' . substr($rawVto, 6, 2)
            : date('Y-m-d', strtotime('+10 days'));

        $qrUrl = self::buildQrUrl([
            'fecha_emision' => $req['fecha_emision'],
            'pto_vta'       => $ptoVta,
            'cbte_tipo'     => $cbteTipo,
            'cbte_nro'      => $nextNro,
            'imp_total'     => $req['imp_total'],
            'receptor_cuit' => $req['receptor_cuit'],
            'cae'           => $cae,
        ], $emisorCuit);

        return [
            'cbte_nro' => $nextNro,
            'cae'      => $cae,
            'cae_vto'  => $caeVto,
            'qr_url'   => $qrUrl,
            'raw'      => json_decode((string)json_encode($res), true) ?: [],
        ];
    }

    /** @return array{razon_social: string, domicilio_fiscal: string, condicion_iva: string, condicion_iva_arca_id: int} */
    public function queryPadronA5(string $cuit): array
    {
        $mode = $this->mode();
        if ($mode === 'simulacion') {
            throw new RuntimeException('Para consultar el Padrón A5 de ARCA cambiá el modo de la empresa a Homologación o Producción y cargá su certificado.');
        }

        $emisorCuit = Security::normalizeCuit((string)($this->company['emisor_cuit'] ?? ''));
        $targetCuit = Security::normalizeCuit($cuit);
        if (!Security::isValidCuit($targetCuit)) {
            throw new RuntimeException('CUIT inválido para consulta de padrón.');
        }

        $ta = $this->getTa('ws_sr_padron_a5');
        $client = $this->soapClient(self::ENDPOINTS[$mode]['padron'], SOAP_1_1);
        $resp = $client->getPersona_v2([
            'token'            => $ta['token'],
            'sign'             => $ta['sign'],
            'cuitRepresentada' => (int)$emisorCuit,
            'idPersona'        => (int)$targetCuit,
        ]);

        $persona = $resp->personaReturn->datosGenerales ?? null;
        if (!$persona) {
            $errConst = $resp->personaReturn->errorConstancia->error ?? null;
            if (is_array($errConst)) {
                $errConst = implode(' | ', array_map('strval', $errConst));
            }
            $extra = $errConst ? ' (' . trim((string)$errConst) . ')' : '';
            throw new RuntimeException('ARCA Padrón A5 no devolvió datos generales para el CUIT ' . $targetCuit . $extra . '.');
        }

        $razon = trim((string)($persona->razonSocial ?? ''));
        if ($razon === '') {
            $razon = trim(((string)($persona->apellido ?? '')) . ' ' . ((string)($persona->nombre ?? '')));
        }

        $dom = $persona->domicilioFiscal ?? null;
        $domParts = array_filter([
            (string)($dom->direccion ?? ''),
            (string)($dom->localidad ?? ''),
            (string)($dom->descripcionProvincia ?? ''),
            !empty($dom->codPostal) ? 'CP ' . $dom->codPostal : '',
        ]);
        $domicilio = implode(', ', $domParts);

        $condCode = 'CONSUMIDOR_FINAL';
        $condId = 5;
        $monotributo = $resp->personaReturn->datosMonotributo ?? null;
        $regGen = $resp->personaReturn->datosRegimenGeneral ?? null;

        if ($monotributo !== null && !empty($monotributo->categoriaMonotributo)) {
            $condCode = 'MONOTRIBUTO';
            $condId = 6;
        } elseif ($regGen !== null && !empty($regGen->impuesto)) {
            $imps = is_array($regGen->impuesto) ? $regGen->impuesto : [$regGen->impuesto];
            foreach ($imps as $imp) {
                $idImp = (int)($imp->idImpuesto ?? 0);
                if ($idImp === 30) {
                    $condCode = 'IVA_RI';
                    $condId = 1;
                    break;
                }
                if ($idImp === 32) {
                    $condCode = 'EXENTO';
                    $condId = 4;
                }
            }
        }

        return [
            'razon_social'          => $razon,
            'domicilio_fiscal'      => $domicilio,
            'condicion_iva'         => $condCode,
            'condicion_iva_arca_id' => $condId,
        ];
    }

    /** @return array{token: string, sign: string} */
    private function getTa(string $service): array
    {
        $mode = $this->mode();
        $cid = $this->companyId();
        $pdo = Database::pdo();

        $stmt = $pdo->prepare(
            'SELECT token, sign FROM arca_tokens WHERE company_id = ? AND mode = ? AND service = ? AND expires_at > DATE_ADD(NOW(), INTERVAL 5 MINUTE) LIMIT 1'
        );
        $stmt->execute([$cid, $mode, $service]);
        $cached = $stmt->fetch();
        if ($cached) {
            return ['token' => (string)$cached['token'], 'sign' => (string)$cached['sign']];
        }

        $certRel = (string)($this->company['arca_cert_path'] ?? '');
        $keyRel  = (string)($this->company['arca_key_path'] ?? '');
        $certDir = STORAGE_PATH . '/certs/company_' . $cid;
        $certFile = $certDir . '/' . basename($certRel);
        $keyFile  = $certDir . '/' . basename($keyRel);

        if ($certRel === '' || $keyRel === '' || !is_file($certFile) || !is_file($keyFile)) {
            throw new RuntimeException('Faltan el certificado (.crt) o la clave privada (.key) de ARCA en Ajustes de esta empresa.');
        }

        $keyPass = Security::decrypt($this->company['arca_key_pass_enc'] ?? null);

        $traXml = sprintf(
            '<?xml version="1.0" encoding="UTF-8"?>' .
            '<loginTicketRequest version="1.0">' .
            '<header><uniqueId>%d</uniqueId><generationTime>%s</generationTime><expirationTime>%s</expirationTime></header>' .
            '<service>%s</service>' .
            '</loginTicketRequest>',
            time(),
            date('c', time() - 600),
            date('c', time() + 600),
            htmlspecialchars($service, ENT_XML1, 'UTF-8')
        );

        $tmpIn  = tempnam(STORAGE_PATH . '/uploads', 'tra_');
        $tmpOut = tempnam(STORAGE_PATH . '/uploads', 'cms_');
        if ($tmpIn === false || $tmpOut === false) {
            throw new RuntimeException('No se pudieron crear archivos temporales para firmar el TRA de ARCA.');
        }

        try {
            file_put_contents($tmpIn, $traXml);
            $certPem = 'file://' . $certFile;
            $keySpec = ['file://' . $keyFile, $keyPass];

            $signed = false;
            $cmsB64 = '';
            if (function_exists('openssl_cms_sign')) {
                $signed = @openssl_cms_sign($tmpIn, $tmpOut, $certPem, $keySpec, [], OPENSSL_CMS_BINARY, OPENSSL_ENCODING_DER);
                if ($signed) {
                    $cmsB64 = base64_encode((string)file_get_contents($tmpOut));
                }
            }
            if (!$signed) {
                $ok = @openssl_pkcs7_sign($tmpIn, $tmpOut, $certPem, $keySpec, [], !PKCS7_DETACHED);
                if (!$ok) {
                    throw new RuntimeException('No se pudo firmar el TRA con el certificado/clave privada. Verificá la passphrase o que el par .crt/.key coincida.');
                }
                $mime = (string)file_get_contents($tmpOut);
                $parts = preg_split("/\r?\n\r?\n/", $mime);
                $cmsB64 = trim((string)($parts[1] ?? ''));
            }

            $wsaa = $this->soapClient(self::ENDPOINTS[$mode]['wsaa']);
            $resp = $wsaa->loginCms(['in0' => $cmsB64]);
            $taXmlStr = (string)($resp->loginCmsReturn ?? '');

            $prev = libxml_use_internal_errors(true);
            $taXml = simplexml_load_string($taXmlStr, SimpleXMLElement::class, LIBXML_NONET);
            libxml_use_internal_errors($prev);
            if ($taXml === false || empty($taXml->credentials->token) || empty($taXml->credentials->sign)) {
                throw new RuntimeException('Respuesta de Ticket de Acceso (WSAA) inválida.');
            }

            $token = (string)$taXml->credentials->token;
            $sign  = (string)$taXml->credentials->sign;
            $expIso = (string)($taXml->header->expirationTime ?? '');
            $expTs = $expIso !== '' ? strtotime($expIso) : (time() + 11 * 3600);
            $expDb = date('Y-m-d H:i:s', $expTs ?: (time() + 11 * 3600));

            $up = $pdo->prepare(
                'INSERT INTO arca_tokens (company_id, mode, service, token, sign, expires_at) VALUES (?, ?, ?, ?, ?, ?)
                 ON DUPLICATE KEY UPDATE token = VALUES(token), sign = VALUES(sign), expires_at = VALUES(expires_at)'
            );
            $up->execute([$cid, $mode, $service, $token, $sign, $expDb]);

            return ['token' => $token, 'sign' => $sign];
        } finally {
            @unlink($tmpIn);
            @unlink($tmpOut);
        }
    }

    private function getUltimoAutorizado(SoapClient $wsfe, array $ta, int $ptoVta, int $cbteTipo): int
    {
        $emisorCuit = Security::normalizeCuit((string)($this->company['emisor_cuit'] ?? ''));
        $res = $wsfe->FECompUltimoAutorizado([
            'Auth' => [
                'Token' => $ta['token'],
                'Sign'  => $ta['sign'],
                'Cuit'  => (int)$emisorCuit,
            ],
            'PtoVta'   => $ptoVta,
            'CbteTipo' => $cbteTipo,
        ]);
        return (int)($res->FECompUltimoAutorizadoResult->CbteNro ?? 0);
    }

    private function soapClient(string $wsdl, int $soapVersion = SOAP_1_2): SoapClient
    {
        if (!class_exists(SoapClient::class)) {
            throw new RuntimeException('La extensión PHP SOAP no está habilitada en el servidor.');
        }
        $context = stream_context_create([
            'ssl' => [
                'verify_peer'      => true,
                'verify_peer_name' => true,
                'ciphers'          => 'DEFAULT@SECLEVEL=1',
            ],
        ]);
        return new SoapClient($wsdl, [
            'soap_version'       => $soapVersion,
            'exceptions'         => true,
            'trace'              => false,
            'connection_timeout' => 20,
            'cache_wsdl'         => WSDL_CACHE_DISK,
            'stream_context'     => $context,
        ]);
    }
}

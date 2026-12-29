<?php

/**
 * Invoice Ninja (https://invoiceninja.com).
 *
 * @link https://github.com/invoiceninja/invoiceninja source repository
 *
 * @copyright Copyright (c) 2026. Invoice Ninja LLC (https://invoiceninja.com)
 *
 * @license https://www.elastic.co/licensing/elastic-license
 */

namespace App\Services\EDocument\Standards\Verifactu\Models;

class BaseTypes
{
    // Common types
    public const VERSION_TYPE = 'string';
    public const NIF_TYPE = 'string';
    public const FECHA_TYPE = 'string'; // ISO 8601 date
    public const TEXT_MAX_18_TYPE = 'string';
    public const TEXT_MAX_20_TYPE = 'string';
    public const TEXT_MAX_30_TYPE = 'string';
    public const TEXT_MAX_50_TYPE = 'string';
    public const TEXT_MAX_60_TYPE = 'string';
    public const TEXT_MAX_64_TYPE = 'string';
    public const TEXT_MAX_70_TYPE = 'string';
    public const TEXT_MAX_100_TYPE = 'string';
    public const TEXT_MAX_120_TYPE = 'string';
    public const TEXT_MAX_500_TYPE = 'string';
    public const IMPORTE_SGN_12_2_TYPE = 'float';
    public const TIPO_HUELLA_TYPE = 'string';
    public const TIPO_PERIODO_TYPE = 'string';
    public const CLAVE_TIPO_FACTURA_TYPE = 'string';
    public const CLAVE_TIPO_RECTIFICATIVA_TYPE = 'string';
    public const SIMPLIFICADA_CUALIFICADA_TYPE = 'string';
    public const COMPLETA_SIN_DESTINATARIO_TYPE = 'string';
    public const MACRODATO_TYPE = 'string';
    public const TERCEROS_O_DESTINATARIO_TYPE = 'string';
    public const GENERADO_POR_TYPE = 'string';
    public const SIN_REGISTRO_PREVIO_TYPE = 'string';
    public const SUBSANACION_TYPE = 'string';
    public const RECHAZO_PREVIO_TYPE = 'string';
    public const FIN_REQUERIMIENTO_TYPE = 'string';
    public const INCIDENCIA_TYPE = 'string';
}

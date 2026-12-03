<?php

namespace App\Support\Impresos;

use App\Enums\BranchModule;
use App\Models\Branch;
use App\Models\Emisor;
use App\Support\BranchBrand;
use App\Support\CajaLetterhead;
use Carbon\CarbonInterface;

/**
 * Marca de un IMPRESO: lo que lleva el membrete y el pie de cualquier documento (PDF con dompdf o
 * HTML que se imprime en el navegador) para la sede donde pasó la cosa, o para la instancia si no
 * hay sede. Es la única fuente de los textos del membrete, para que todos los impresos digan lo mismo.
 *
 * Parte de BranchBrand (marca BRAND_* con lo de la sede encima: logotipo, dirección, teléfono, horario
 * y datos sanitarios en bloque). Nada se inventa: un dato vacío no se imprime. Los impresos de caja
 * (forCaja) ponen encima la identidad fiscal del emisor activo (razón social, RFC, domicilio).
 */
final class PrintBrand
{
    /** @param  array<string, mixed>  $b */
    private function __construct(
        public readonly array $b,
        public readonly ?string $logoFile,
        public readonly ?string $logoUrl,
        public readonly ?Branch $branch,
    ) {}

    /** Marca de la sede dada (o de la instancia). */
    public static function for(?Branch $branch = null): self
    {
        // Una sede cargada a medias (`branch:id,name`) perdería su dirección y sus datos sanitarios.
        if ($branch && ! array_key_exists('is_main', $branch->getAttributes())) {
            $branch = Branch::find($branch->getKey()) ?? $branch;
        }
        $b = BranchBrand::resolve($branch);

        return new self($b, BranchBrand::logoFile($branch), $b['logo_url'] ?? null, $branch);
    }

    /**
     * Impresos de caja (nota de venta, hoja del corte): la identidad fiscal del emisor activo manda
     * sobre razón social, RFC, domicilio, teléfono, correo y logotipo (CajaLetterhead), y la sede
     * aporta el resto (horario, datos sanitarios).
     */
    public static function forCaja(?Branch $branch = null, ?Emisor $emisor = null): self
    {
        $self = self::for($branch);
        $emisor ??= CajaLetterhead::emisor();
        if (! $emisor) {
            return $self;
        }

        $b = $self->b;
        $b['legal_name'] = trim((string) $emisor->razon_social) ?: $b['legal_name'];
        $b['tax_id'] = trim((string) $emisor->rfc) ?: $b['tax_id'];
        $address = implode(', ', array_filter([
            trim(($emisor->calle ?? '').' '.($emisor->num_ext ?? '')), $emisor->colonia, $emisor->municipio,
            $emisor->codigo_postal ? 'C.P. '.$emisor->codigo_postal : null, $emisor->estado,
        ]));
        $b['address'] = $address ?: $b['address'];
        $b['contact_phone'] = trim((string) $emisor->telefono) ?: $b['contact_phone'];
        $b['contact_email'] = trim((string) $emisor->email) ?: $b['contact_email'];

        $head = CajaLetterhead::for($emisor);
        $logoUrl = $head['logo_url'] ?? $self->logoUrl;

        return new self($b, $self->logoFile, $logoUrl, $self->branch);
    }

    /** Un valor de la marca resuelta, como texto (vacío si no existe). */
    /**
     * Red de demostración (DEMO_RED): el membrete lleva solo logo y nombre. Nada de dirección, teléfonos, correo,
     * web, razón social, RFC ni datos sanitarios reales del centro, para que un impreso del demo no pase por un
     * documento auténtico. La leyenda legal y el aviso del pie son los de la demostración (PLAN de la red).
     */
    private const DEMO_BLANK = [
        'address', 'contact_phone', 'contact_email', 'website', 'schedule', 'legal_name', 'tax_id', 'privacy_url',
        'sanitary_license', 'sanitary_license_label', 'sanitary_responsible', 'sanitary_responsible_specialty',
        'sanitary_responsible_license', 'sanitary_responsible_specialty_license',
    ];

    public function get(string $key): string
    {
        if (\App\Support\DemoLegend::enabled()) {
            if (in_array($key, self::DEMO_BLANK, true)) {
                return '';
            }
            if ($key === 'legal_footer') {
                return \App\Support\DemoLegend::PDF_WATERMARK.': documento de demostración con datos ficticios; no es un documento del centro.';
            }
            if ($key === 'privacy_notice') {
                return \App\Support\DemoLegend::text();
            }
        }

        return trim((string) ($this->b[$key] ?? ''));
    }

    /** Nombre comercial (de la marca; la sede no lo cambia). */
    public function name(): string
    {
        return $this->get('clinic_name');
    }

    /** Nombre de la sede cuando no es la principal («Sucursal Norte»), vacío si no aplica. */
    public function branchLabel(): string
    {
        if (! $this->branch || $this->branch->is_main) {
            return '';
        }

        return trim((string) $this->branch->name);
    }

    public function accent(): string
    {
        return $this->get('color_primary') ?: '#0d9488';
    }

    /** «Razón social · RFC XXX» (lo que haya). */
    public function legalLine(): string
    {
        return implode(' · ', array_filter([
            $this->get('legal_name'),
            $this->get('tax_id') !== '' ? 'RFC '.$this->get('tax_id') : '',
        ]));
    }

    /** @return list<string> dirección, teléfonos, horario, web y correo, solo los que existen */
    public function contactLines(): array
    {
        return array_values(array_filter([
            $this->get('address'),
            $this->get('contact_phone') !== '' ? 'Tel. '.$this->get('contact_phone') : '',
            $this->get('schedule') !== '' ? 'Horario: '.$this->get('schedule') : '',
            $this->get('website'),
            $this->get('contact_email'),
        ]));
    }

    public function contactLine(): string
    {
        return implode(' · ', $this->contactLines());
    }

    /** Licencia sanitaria o aviso de funcionamiento COFEPRIS, con su etiqueta. */
    public function licenseLine(): string
    {
        $license = $this->get('sanitary_license');

        return $license === '' ? '' : ($this->get('sanitary_license_label') ?: 'Licencia sanitaria').' '.$license;
    }

    /** «Responsable sanitario: Dr. X, Especialidad, cédula profesional N, cédula de especialidad M». */
    public function responsibleLine(): string
    {
        $name = $this->get('sanitary_responsible');
        if ($name === '') {
            return '';
        }

        return 'Responsable sanitario: '.$name.implode('', array_filter([
            $this->get('sanitary_responsible_specialty') !== '' ? ', '.$this->get('sanitary_responsible_specialty') : '',
            $this->get('sanitary_responsible_license') !== '' ? ', cédula profesional '.$this->get('sanitary_responsible_license') : '',
            $this->get('sanitary_responsible_specialty_license') !== '' ? ', cédula de especialidad '.$this->get('sanitary_responsible_specialty_license') : '',
        ]));
    }

    /** @return list<string> */
    public function sanitaryLines(): array
    {
        return array_values(array_filter([$this->licenseLine(), $this->responsibleLine()]));
    }

    public function sanitaryLine(): string
    {
        return implode(' · ', $this->sanitaryLines());
    }

    /**
     * Leyenda legal del pie. La de la marca habla de documento clínico, así que un impreso que no lo
     * es (nota de venta, hoja del corte) no la lleva. La leyenda del demo sí sale siempre: es la que evita que
     * un impreso del demo pase por auténtico.
     */
    public function legalFooter(bool $clinical = true): string
    {
        return ($clinical || \App\Support\DemoLegend::enabled()) ? $this->get('legal_footer') : '';
    }

    /** Aviso de privacidad corto con la URL del aviso integral. */
    public function privacyLine(): string
    {
        return trim($this->get('privacy_notice').($this->get('privacy_url') !== '' ? ' Aviso de privacidad: '.$this->get('privacy_url') : ''));
    }

    /** «Chihuahua, Chih., a 24 de octubre de 2026» (o solo la fecha sin lugar configurado). */
    public function placeAndDate(CarbonInterface $date): string
    {
        $text = $date->copy()->locale('es')->translatedFormat('j \d\e F \d\e Y');
        $place = $this->get('document_place');

        return $place !== '' ? "{$place}, a {$text}" : ucfirst($text);
    }

    /** ¿La sede entrega resultados por el portal? (sin sede: lo que diga la instancia). */
    public function portalEnabled(): bool
    {
        return $this->branch ? $this->branch->hasModule(BranchModule::PORTAL) : true;
    }

    /** Logotipo para el motor que imprime: ruta en disco para dompdf, URL para el navegador. */
    public function logo(bool $web = false): ?string
    {
        return $web ? $this->logoUrl : $this->logoFile;
    }
}

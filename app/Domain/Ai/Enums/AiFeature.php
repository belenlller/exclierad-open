<?php

namespace App\Domain\Ai\Enums;

/**
 * Funciones de IA del sistema. Cada una decide su modelo por defecto (Flash económico para tareas de
 * alto volumen / extracción; Pro para razonamiento clínico). El valor string se guarda en
 * ai_usage_logs.feature para reportar el consumo por función.
 */
enum AiFeature: string
{
    // Captura
    case CAPTURA_ID_PACIENTE = 'captura_id_paciente'; // foto de identificación → datos del paciente

    // Médicos
    case DICTADO_REPORTE = 'dictado_reporte';
    case ESTRUCTURA_DICTADO = 'estructura_dictado';     // Opus separa el dictado en secciones + CIE
    case APOYO_INTERPRETACION = 'apoyo_interpretacion'; // apoyo IA radiológico (imagen) — MedGemma
    case RESIDENTE_CHAT = 'residente_chat';             // asistente clínico que revisa el histórico
    // Ilustración para paciente: edición de imagen sobre un recorte de la mastografía.
    case ILUSTRACION_MASTOGRAFIA = 'ilustracion_mastografia';

    // Administración (a futuro)
    case REPORTE_NARRADO = 'reporte_narrado';

    public function label(): string
    {
        return match ($this) {
            self::CAPTURA_ID_PACIENTE => 'Captura de paciente por foto de ID',
            self::DICTADO_REPORTE => 'Dictado de reporte',
            self::ESTRUCTURA_DICTADO => 'Estructura del dictado (Opus)',
            self::APOYO_INTERPRETACION => 'Apoyo de interpretación (imagen)',
            self::RESIDENTE_CHAT => 'Residente (asistente clínico)',
            self::ILUSTRACION_MASTOGRAFIA => 'Ilustración para paciente (mastografía)',
            self::REPORTE_NARRADO => 'Reporte narrado',
        };
    }

    /** Slug del modelo por defecto (debe existir en ai_models.slug). */
    public function defaultModelSlug(): string
    {
        return match ($this) {
            self::CAPTURA_ID_PACIENTE,
            self::REPORTE_NARRADO => 'gemini-3.8-flash',

            // Dictado (transcripción de audio) → Gemini 3.1 Flash Lite (rápido; la estructura usa Pro).
            self::DICTADO_REPORTE => 'gemini-3.1-flash-lite',

            // Residente: Gemini 3.1 Pro (el flujo es multi-turno sobre GeminiClient; pasarlo a Claude
            // requeriría reescribir el servicio).
            self::RESIDENTE_CHAT => 'gemini-3.1-pro',

            // Estructura del dictado: el provider real lo decide services.dictation.structure_provider
            // (opus = Claude Opus 5.5, por defecto | gemini). Este slug es el de Gemini (respaldo).
            self::ESTRUCTURA_DICTADO => 'gemini-3.1-pro',

            // Apoyo radiológico = MedGemma (especializado en imagen médica, vía Vertex).
            self::APOYO_INTERPRETACION => 'medgemma-radiology',

            // Ilustración para paciente: modelo de edición de imagen (services.illustration.image_model).
            self::ILUSTRACION_MASTOGRAFIA => 'gemini-3-pro-image',
        };
    }
}

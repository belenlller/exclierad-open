import { promptDialog } from '@/composables/useDialogs';

/**
 * Celular de WhatsApp del paciente (BX-24): un solo comportamiento para «Compartir WhatsApp» (Procedimientos)
 * y la entrega por WhatsApp (Lista de trabajo). Precarga el celular registrado (phone_primary, si no
 * phone_secondary), lo muestra y deja corregirlo antes de abrir wa.me.
 *   - registeredPhone(patient) → celular registrado o ''.
 *   - askWhatsAppDigits(registered) → dígitos con código de país (10 dígitos = México, 52) | null si se cancela.
 */
export const registeredPhone = (patient) => (patient?.phone_primary || patient?.phone_secondary || '').trim();

export const askWhatsAppDigits = async (registered) => {
  const phone = await promptDialog({
    title: 'Compartir por WhatsApp',
    message: 'Se abrirá WhatsApp con el enlace personal de resultados del paciente. Revise el número; si captura 10 dígitos se toma como número de México (+52).',
    label: 'Número de WhatsApp del paciente', value: registered || '+52', placeholder: '+52 614 000 0000',
    inputmode: 'tel', required: true, confirmText: 'Abrir WhatsApp',
    validate: (v) => {
      const n = v.replace(/\D/g, '').length;
      return n >= 10 && n <= 15 ? null : 'Escriba un número de 10 dígitos o con código de país (hasta 15 dígitos).';
    },
  });
  if (phone === null || phone.trim() === '') return null;
  const digits = phone.replace(/\D/g, '');
  return digits.length === 10 ? `52${digits}` : digits;
};

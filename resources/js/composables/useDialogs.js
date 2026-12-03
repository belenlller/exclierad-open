import { reactive } from 'vue';

/**
 * Diálogos propios en lugar de los nativos del navegador (window.confirm, .prompt, .alert; BX-14, BX-20): no bloquean la pestaña,
 * siguen el sistema de diseño y validan lo que se captura. Estado único a nivel de módulo; lo pinta
 * <AppDialogs /> dentro de AppLayout. Cada llamada devuelve una promesa:
 *   - confirmDialog({ title, message, confirmText, tone }) → true | false
 *   - promptDialog({ title, message, label, value, placeholder, required, minLength, multiline,
 *                    inputmode, validate(v) → mensaje de error | null }) → texto | null (si se cancela)
 *   - alertDialog({ title, message }) → undefined (al cerrar)
 * Un diálogo nuevo cancela el que estuviera abierto.
 */
export const dialogState = reactive({
  open: false,
  kind: 'confirm', // 'confirm' | 'prompt' | 'alert'
  title: '',
  message: '',
  confirmText: 'Aceptar',
  cancelText: 'Cancelar',
  tone: 'primary', // 'primary' | 'destructive'
  label: '',
  value: '',
  placeholder: '',
  required: false,
  minLength: 0,
  multiline: false,
  inputmode: 'text',
  validate: null,
  error: '',
  resolve: null,
});

function open(kind, opts, cancelValue) {
  if (dialogState.resolve) dialogState.resolve(dialogState.kind === 'confirm' ? false : null);
  return new Promise((resolve) => {
    Object.assign(dialogState, {
      kind,
      title: opts.title ?? '',
      message: opts.message ?? '',
      confirmText: opts.confirmText ?? (kind === 'alert' ? 'Entendido' : 'Aceptar'),
      cancelText: opts.cancelText ?? 'Cancelar',
      tone: opts.tone ?? 'primary',
      label: opts.label ?? '',
      value: opts.value ?? '',
      placeholder: opts.placeholder ?? '',
      required: !!opts.required,
      minLength: opts.minLength ?? 0,
      multiline: !!opts.multiline,
      inputmode: opts.inputmode ?? 'text',
      validate: opts.validate ?? null,
      error: '',
      resolve: (v) => {
        dialogState.resolve = null;
        dialogState.open = false;
        resolve(v === undefined ? cancelValue : v);
      },
      open: true,
    });
  });
}

const asOpts = (o) => (typeof o === 'string' ? { message: o } : o ?? {});

export const confirmDialog = (opts) => open('confirm', asOpts(opts), false);
export const promptDialog = (opts) => open('prompt', asOpts(opts), null);
export const alertDialog = (opts) => open('alert', { title: 'Aviso', ...asOpts(opts) }, undefined);

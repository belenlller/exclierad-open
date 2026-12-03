{{-- Botones de los impresos que se abren en el navegador: `data-imprimir` y `data-cerrar`. Sin manejadores en
     línea (onclick): la CSP solo deja correr scripts con el nonce de la petición (App\Support\ContentSecurityPolicy).
     Nunca se imprime solo al cargar (MF-05): el diálogo nativo bloqueaba la pestaña; se usa el botón visible. --}}
<script nonce="{{ \Illuminate\Support\Facades\Vite::cspNonce() }}">
    document.addEventListener('click', function (e) {
        var b = e.target.closest('[data-imprimir], [data-cerrar]');
        if (!b) return;
        if (b.hasAttribute('data-imprimir')) window.print(); else window.close();
    });
</script>

<div id="modal-wa-imagen" class="fixed inset-0 z-50 hidden print:hidden" aria-hidden="true">
    <div class="absolute inset-0 bg-black/50" data-wa-imagen-cerrar></div>
    <div class="relative mx-auto mt-16 w-full max-w-md rounded-2xl border border-gray-200 bg-white p-5 shadow-xl dark:border-gray-700 dark:bg-gray-800">
        <h2 class="text-lg font-semibold text-gray-900 dark:text-gray-100">Enviar imagen del comprobante</h2>
        <p class="mt-1 text-sm text-gray-500 dark:text-gray-400">Se genera una imagen nítida del recibo y se manda por WhatsApp. Llega si el cliente escribió en las últimas 24 horas.</p>

        <div class="mt-4 space-y-4">
            <label id="wa-imagen-label-registrado" class="flex cursor-pointer items-start gap-3 rounded-xl border border-gray-200 p-3 dark:border-gray-600">
                <input type="radio" name="destino_imagen" value="registrado" class="mt-1 text-emerald-600 focus:ring-emerald-500">
                <span>
                    <span class="block text-sm font-medium text-gray-900 dark:text-gray-100">Número registrado</span>
                    <span id="wa-imagen-tel-registrado" class="block font-mono text-xs text-gray-500 dark:text-gray-400">Sin teléfono en el cliente</span>
                </span>
            </label>

            <label class="flex cursor-pointer items-start gap-3 rounded-xl border border-gray-200 p-3 dark:border-gray-600">
                <input type="radio" name="destino_imagen" value="otro" class="mt-1 text-emerald-600 focus:ring-emerald-500">
                <span class="min-w-0 flex-1">
                    <span class="block text-sm font-medium text-gray-900 dark:text-gray-100">Otro número</span>
                    <input type="text" id="wa-imagen-telefono-otro" maxlength="40"
                           placeholder="Ej: 0981 123 456"
                           class="mt-2 w-full rounded-lg border border-gray-300 px-3 py-2 text-sm dark:border-gray-600 dark:bg-gray-900 dark:text-gray-100"
                           disabled>
                </span>
            </label>

            <p id="wa-imagen-estado" class="hidden text-sm" role="status"></p>

            <div class="flex justify-end gap-2 pt-1">
                <button type="button" data-wa-imagen-cerrar
                        class="rounded-lg bg-gray-100 px-4 py-2 text-sm font-medium text-gray-700 hover:bg-gray-200 dark:bg-gray-700 dark:text-gray-200">
                    Cerrar
                </button>
                <button type="button" id="btn-wa-imagen-enviar"
                        class="rounded-lg bg-emerald-600 px-4 py-2 text-sm font-medium text-white hover:bg-emerald-500 disabled:cursor-wait disabled:opacity-70">
                    Enviar imagen
                </button>
            </div>
        </div>
    </div>
</div>

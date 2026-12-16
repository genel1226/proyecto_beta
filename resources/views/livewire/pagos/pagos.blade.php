<div>
    <x-pagina-titulo icono="banknotes" titulo="Pagos">
        @can('beta.pagos.create')
            <flux:modal.trigger name="pago-form">
                <flux:button icon="plus" variant="primary" wire:click="nuevo">Registrar pago</flux:button>
            </flux:modal.trigger>
        @endcan
    </x-pagina-titulo>

    {{-- ===== Registrar / corregir pago ===== --}}
    <flux:modal name="pago-form" class="max-w-[50vw]! lg:max-w-[560px]! w-full!">
        <div class="space-y-6">
            <div>
                <flux:heading size="lg">
                    <div class="flex gap-2">
                        <flux:icon.banknotes />
                        {{ $pago_id ? 'Corregir fecha del pago' : 'Registrar pago' }}
                    </div>
                </flux:heading>
                @if (! $pago_id)
                    <flux:text class="mt-1">Cada pago renueva la licencia por un período más.</flux:text>
                @endif
            </div>

            <flux:separator />

            <div class="grid grid-cols-1 sm:grid-cols-2 gap-4">
                @if ($pago_id)
                    <div class="sm:col-span-2 rounded-lg border border-zinc-200 dark:border-zinc-700 p-3 text-sm">
                        {{ $editando_detalle }}
                    </div>
                @else
                    <div class="sm:col-span-2">
                        <x-select-buscador wire:model.live="licencia_id" label="Licencia *"
                            placeholder="Selecciona una licencia..." buscar-placeholder="Buscar por código o empresa..."
                            vacio="No hay licencias vigentes para renovar." :opciones="$opcionesLicencias" />
                    </div>
                @endif

                <flux:input label="Fecha de pago *" type="date" max="{{ today()->toDateString() }}"
                    wire:model.live="fecha_pago" />

                @if ($pago_id)
                    {{-- Corrigiendo: el monto se ve, pero no se edita (sin wire:model, y el servidor lo ignora) --}}
                    <flux:input label="Monto del período (USD)" :value="$monto" disabled />

                    @if ($implementacion)
                        <flux:input label="Implementación (USD)" :value="$implementacion_monto" disabled />
                    @endif

                    <div class="sm:col-span-2 flex justify-between rounded-lg bg-zinc-50 dark:bg-zinc-800/50 px-3 py-2 text-sm font-semibold">
                        <span>TOTAL DEL PAGO</span>
                        <span class="tabular-nums">${{ number_format($totalPago, 2) }}</span>
                    </div>
                @else
                    <flux:input label="Monto del período (USD) *" type="number" min="0" step="0.01"
                        wire:model.live.debounce.500ms="monto" placeholder="0.00"
                        :description="$pago_id ? null : 'Se propone el monto por período de la licencia.'" />

                    {{-- Implementación: por si este pago también la cobra --}}
                    <div class="sm:col-span-2 space-y-3">
                        <flux:switch wire:model.live="implementacion" label="Incluir implementación"
                            description="Se suma al monto del período en este pago." />

                        @if ($implementacion)
                            <flux:input label="Implementación (USD) *" type="number" min="0.01" step="0.01"
                                wire:model.live.debounce.500ms="implementacion_monto" placeholder="0.00" />
                        @endif
                    </div>
                @endif

                @if ($licenciaElegida?->periodicidad === 'P')
                    <div class="sm:col-span-2">
                        <flux:input label="Nuevo vencimiento *" type="date"
                            min="{{ $licenciaElegida->fecha_vencimiento->copy()->addDay()->toDateString() }}"
                            wire:model.live="renovar_hasta"
                            description="Licencia personalizada: indica hasta cuándo cubre este pago." />
                    </div>
                @endif
            </div>

            @if ($licenciaElegida)
                <div
                    class="rounded-lg border border-blue-200 dark:border-blue-900 bg-blue-50 dark:bg-blue-950/30 p-3 text-sm text-blue-800 dark:text-blue-300">
                    Vence actualmente el <strong>{{ $licenciaElegida->fecha_vencimiento->format('d/m/Y') }}</strong>.
                    @if ($nuevoVencimiento)
                        Con este pago pasará a vencer el <strong>{{ $nuevoVencimiento->format('d/m/Y') }}</strong>.
                    @endif
                </div>
            @endif

            @if ($implementacion && ! $pago_id)
                <div class="rounded-lg border border-zinc-200 dark:border-zinc-700 p-3 text-sm space-y-1">
                    <div class="flex justify-between">
                        <span>Período</span>
                        <span class="tabular-nums">${{ number_format(is_numeric($monto) ? (float) $monto : 0, 2) }}</span>
                    </div>
                    <div class="flex justify-between">
                        <span>Implementación</span>
                        <span class="tabular-nums">${{ number_format(is_numeric($implementacion_monto) ? (float) $implementacion_monto : 0, 2) }}</span>
                    </div>
                    <flux:separator />
                    <div class="flex justify-between font-semibold">
                        <span>TOTAL DEL PAGO</span>
                        <span class="tabular-nums">${{ number_format($totalPago, 2) }}</span>
                    </div>
                </div>
            @endif

            @if ($pago_id)
                <div
                    class="rounded-lg border border-amber-300 dark:border-amber-800 bg-amber-50 dark:bg-amber-950/30 p-3 text-sm text-amber-800 dark:text-amber-300">
                    Solo se corrige la <strong>fecha</strong>. El monto, la implementación y el vencimiento de la
                    licencia no cambian. Si el monto está mal, anula el pago y regístralo de nuevo.
                </div>
            @endif

            <div class="flex items-center">
                <flux:text class="text-xs">* Campos obligatorios</flux:text>
                <flux:spacer />
                <flux:button type="button" wire:click="guardar" variant="primary" :disabled="! $this->puedeGuardar">
                    {{ $pago_id ? 'Guardar fecha' : 'Registrar pago' }}
                </flux:button>
            </div>
        </div>
    </flux:modal>

    {{-- ===== Anular pago (solo la última renovación de la licencia) ===== --}}
    <flux:modal name="confirmar-eliminar-pago" class="min-w-[22rem] max-w-[30rem]">
        <div class="space-y-6">
            <div>
                <flux:heading size="lg">¿Anular el pago?</flux:heading>
                <flux:text class="mt-2">
                    Vas a anular: <strong>{{ $eliminar_detalle }}</strong>.
                </flux:text>
                <flux:text class="mt-2">
                    La licencia volverá a vencer el <strong>{{ $eliminar_vuelve_a }}</strong>. Esta acción no se
                    puede deshacer.
                </flux:text>
            </div>

            <div class="flex gap-2">
                <flux:spacer />
                <flux:modal.close>
                    <flux:button variant="ghost">Cancelar</flux:button>
                </flux:modal.close>
                <flux:button variant="danger" wire:click="eliminar">Sí, anular</flux:button>
            </div>
        </div>
    </flux:modal>

    <div class="tarjeta">
        <livewire:pagos.pagos-tabla />
    </div>
</div>

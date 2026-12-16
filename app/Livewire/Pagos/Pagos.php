<?php

namespace App\Livewire\Pagos;

use App\Models\Licencias\LicenciaPago;
use App\Models\Licencias\Licencias;
use App\Services\AccesoEmpresa;
use Flux\Flux;
use Carbon\CarbonInterface;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\Locked;
use Livewire\Attributes\On;
use Livewire\Component;

/**
 * CRUD de pagos (licencia_pagos).
 *
 *  - Registrar: un pago = una renovación. Extiende el vencimiento de la
 *    licencia un período (o hasta la fecha elegida si es personalizada),
 *    igual que el botón "Renovar" de Licencias. No existen pagos "sueltos":
 *    cada fila de licencia_pagos explica un tramo de vigencia.
 *    Opcionalmente incluye implementación (switch): se guarda aparte en
 *    licencia_pagos.implementacion y el monto del pago es el total cobrado.
 *  - Editar: solo se corrige la FECHA del pago. El monto, la implementación
 *    y las fechas de vencimiento no se tocan: son lo que se cobró y la
 *    historia de la licencia. Si el monto está mal, se anula y se registra de nuevo.
 *  - Anular: solo la ÚLTIMA renovación de una licencia. La licencia vuelve
 *    al vencimiento que tenía antes de ese pago. El pago de la venta /
 *    activación no se anula (para eso está "Dar de baja" en Licencias).
 */
class Pagos extends Component
{
    /** Null = registrando un pago nuevo. #[Locked]: que no se pueda cambiar desde el navegador. */
    #[Locked]
    public ?int $pago_id = null;

    /** Sin tipo: el select puede devolver '' mientras no se elige nada. */
    public $licencia_id = null;

    public string $fecha_pago = '';

    /**
     * Monto del PERÍODO, sin implementación. Lo que se guarda en
     * licencia_pagos.monto es el total: período + implementación.
     * Sin tipo a propósito: si el campo queda vacío llega '' y una propiedad float fallaría.
     */
    public $monto = '';

    /** Si este pago también cobra implementación. */
    public bool $implementacion = false;

    public $implementacion_monto = '';

    /** Solo licencias personalizadas (P): hasta cuándo extiende este pago. */
    public string $renovar_hasta = '';

    /** Texto de solo lectura del pago que se edita. */
    public string $editando_detalle = '';

    // ---- Modal de anular ----

    #[Locked]
    public ?int $eliminar_id = null;

    public string $eliminar_detalle = '';

    public string $eliminar_vuelve_a = '';

    public function mount(): void
    {
        Gate::authorize('beta.pagos.index');
    }

    public function updated(string $property): void
    {
        $this->validarCampo($property);
    }

    public function validarCampo(string $campo): void
    {
        if (array_key_exists($campo, $this->rules())) {
            $this->validateOnly($campo);
        }
    }

    /** Al elegir la licencia se propone su monto por período (se puede cambiar). */
    public function updatedLicenciaId(): void
    {
        $this->renovar_hasta = '';
        $this->resetErrorBag(['renovar_hasta', 'monto', 'implementacion_monto']);

        $licencia = $this->licencia();

        if (! $licencia) {
            return;
        }

        $impl = (float) $licencia->implementacion;
        // Implementación "en cada pago": ya viene sumada en licencias.monto.
        // Se separa para que el switch quede marcado y el desglose sea claro.
        $cadaPago = $impl > 0 && ! $licencia->implementacion_unica;

        $this->implementacion = $cadaPago;
        $this->implementacion_monto = $impl > 0 ? $this->dinero($impl) : '';
        $this->monto = $this->dinero(max((float) $licencia->monto - ($cadaPago ? $impl : 0), 0));
    }

    public function updatedImplementacion(bool $valor): void
    {
        if (! $valor) {
            $this->resetErrorBag('implementacion_monto');

            return;
        }

        // Al encender: se propone la implementación de la licencia, si tiene.
        if (trim((string) $this->implementacion_monto) === '' && ($licencia = $this->licencia())) {
            $impl = (float) $licencia->implementacion;
            $this->implementacion_monto = $impl > 0 ? $this->dinero($impl) : '';
        }
    }

    protected function rules(): array
    {
        $reglas = ['fecha_pago' => ['required', 'date', 'before_or_equal:today']];

        // Corrigiendo: solo la fecha.
        if ($this->pago_id !== null) {
            return $reglas;
        }

        $reglas['monto'] = ['required', 'numeric', 'min:0', 'max:9999999999.99', 'decimal:0,2'];

        if ($this->implementacion) {
            $reglas['implementacion_monto'] = ['required', 'numeric', 'min:0.01', 'max:9999999999.99', 'decimal:0,2'];
        }

        $reglas['licencia_id'] = ['required', 'integer'];

        $licencia = $this->licencia();
        if ($licencia?->periodicidad === 'P') {
            $reglas['renovar_hasta'] = ['required', 'date', 'after:' . $licencia->fecha_vencimiento->toDateString()];
        }

        return $reglas;
    }

    protected function messages(): array
    {
        return [
            'required' => 'El campo :attribute es obligatorio.',
            'date' => 'Escribe una fecha válida.',
            'fecha_pago.before_or_equal' => 'La fecha de pago no puede ser futura.',
            'monto.numeric' => 'Escribe un monto válido, por ejemplo: 30 o 29.90',
            'monto.min' => 'El monto no puede ser negativo.',
            'monto.max' => 'Ese monto es demasiado alto.',
            'monto.decimal' => 'El monto admite como máximo 2 decimales.',
            'implementacion_monto.required' => 'Indica el monto de la implementación.',
            'implementacion_monto.numeric' => 'Escribe un monto válido, por ejemplo: 150 o 99.90',
            'implementacion_monto.min' => 'La implementación debe ser mayor a 0 (o apaga el switch).',
            'implementacion_monto.max' => 'Ese monto es demasiado alto.',
            'implementacion_monto.decimal' => 'La implementación admite como máximo 2 decimales.',
            'licencia_id.required' => 'Elige la licencia que se está pagando.',
            'renovar_hasta.required' => 'Indica hasta cuándo extiende este pago.',
            'renovar_hasta.after' => 'La nueva fecha debe ser posterior al vencimiento actual.',
        ];
    }

    protected function validationAttributes(): array
    {
        return [
            'fecha_pago' => 'fecha de pago',
            'monto' => 'monto del período',
            'implementacion_monto' => 'implementación',
            'licencia_id' => 'licencia',
            'renovar_hasta' => 'nuevo vencimiento',
        ];
    }

    public function getPuedeGuardarProperty(): bool
    {
        if ($this->pago_id !== null) {
            return trim($this->fecha_pago) !== '' && $this->getErrorBag()->isEmpty();
        }

        $licencia = $this->licencia();

        $completos = trim($this->fecha_pago) !== '' && trim((string) $this->monto) !== ''
            && (! $this->implementacion || trim((string) $this->implementacion_monto) !== '')
            && $licencia !== null
            && ($licencia->periodicidad !== 'P' || $this->renovar_hasta !== '');

        return $completos && $this->getErrorBag()->isEmpty();
    }

    /** Botón "+ Registrar pago". */
    public function nuevo(): void
    {
        $this->reset(['pago_id', 'licencia_id', 'monto', 'implementacion', 'implementacion_monto', 'renovar_hasta', 'editando_detalle']);
        $this->fecha_pago = today()->toDateString();
        $this->resetErrorBag();
    }

    #[On('editar-pago')]
    public function abrirEdicion(int $id): void
    {
        if (! $this->autorizar('beta.pagos.edit')) {
            return;
        }

        $pago = LicenciaPago::with('licencia.empresa')->findOrFail($id);

        $this->pago_id = $pago->id;
        $this->licencia_id = $pago->licencia_id;
        $this->fecha_pago = $pago->fecha_pago->toDateString();
        $impl = (float) $pago->implementacion;
        $this->implementacion = $impl > 0;
        $this->implementacion_monto = $impl > 0 ? $this->dinero($impl) : '';
        $this->monto = $this->dinero(max((float) $pago->monto - $impl, 0));
        $this->renovar_hasta = '';
        $this->editando_detalle = $this->describir($pago);

        $this->resetErrorBag();
        $this->modal('pago-form')->show();
    }

    public function guardar(): void
    {
        $editando = $this->pago_id !== null;

        if (! $this->autorizar($editando ? 'beta.pagos.edit' : 'beta.pagos.create')) {
            return;
        }

        $this->monto = trim((string) $this->monto);
        $this->implementacion_monto = trim((string) $this->implementacion_monto);
        $this->validate();

        $editando ? $this->actualizar() : $this->registrar();
    }

    private function registrar(): void
    {
        $licencia = $this->licencia();

        if (! $licencia || ($mensaje = $licencia->motivoNoRenovable())) {
            Flux::toast(heading: 'No se puede registrar', text: $mensaje ?? 'La licencia ya no existe.', variant: 'warning');

            return;
        }

        [$inicio, $fin] = $licencia->periodoRenovacion($this->renovar_hasta);

        DB::transaction(function () use ($licencia, $inicio, $fin) {
            $licencia->pagos()->create([
                'fecha_pago' => $this->fechaConHora($this->fecha_pago),
                'monto' => $this->total(),
                'implementacion' => $this->implementacionCobrada(),
                'fecha_vencimiento_anterior' => $inicio->toDateString(),
                'fecha_vencimiento_nueva' => $fin->toDateString(),
                'registrado_por' => Auth::id(),
            ]);

            $licencia->update([
                'fecha_inicio' => $inicio->toDateString(),
                'fecha_vencimiento' => $fin->toDateString(),
                'estado' => 'V',
            ]);

            AccesoEmpresa::otorgar($licencia);
        });

        $this->terminar("Pago registrado. La licencia {$licencia->codigo_licencia} ahora vence el {$fin->format('d/m/Y')}.");
    }

    private function actualizar(): void
    {
        $pago = LicenciaPago::findOrFail($this->pago_id);

        // Se conserva la hora original; solo cambia el día si se corrigió.
        $hora = $pago->fecha_pago->format('H:i:s');

        // Solo la fecha: el monto y la implementación no se corrigen.
        $pago->update([
            'fecha_pago' => Carbon::parse("{$this->fecha_pago} {$hora}"),
        ]);

        $this->terminar('La fecha del pago se corrigió correctamente.');
    }

    private function terminar(string $mensaje): void
    {
        $this->modal('pago-form')->close();
        $this->dispatch('pago-guardado'); // refresca la tabla

        Flux::toast(heading: 'Listo', text: $mensaje, variant: 'success');

        $this->nuevo();
    }

    // =====================================================================
    // ANULAR: solo la última renovación de cada licencia.
    // =====================================================================

    #[On('confirmar-eliminar-pago')]
    public function confirmarEliminar(int $id): void
    {
        if (! $this->autorizar('beta.pagos.eliminar')) {
            return;
        }

        $pago = LicenciaPago::with('licencia.empresa')->findOrFail($id);

        if ($mensaje = $this->motivoNoAnulable($pago)) {
            Flux::toast(heading: 'No se puede anular', text: $mensaje, variant: 'warning');

            return;
        }

        $this->eliminar_id = $pago->id;
        $this->eliminar_detalle = $this->describir($pago);
        $this->eliminar_vuelve_a = $pago->fecha_vencimiento_anterior->format('d/m/Y');

        $this->modal('confirmar-eliminar-pago')->show();
    }

    public function eliminar(): void
    {
        if (! $this->eliminar_id) {
            return;
        }

        // Se vuelve a validar: el permiso pudo cambiar con el modal abierto.
        if (! $this->autorizar('beta.pagos.eliminar')) {
            $this->cerrarEliminar();

            return;
        }

        $pago = LicenciaPago::with('licencia')->findOrFail($this->eliminar_id);

        if ($mensaje = $this->motivoNoAnulable($pago)) {
            $this->cerrarEliminar();
            Flux::toast(heading: 'No se puede anular', text: $mensaje, variant: 'warning');

            return;
        }

        $licencia = $pago->licencia;

        DB::transaction(function () use ($pago, $licencia) {
            $anterior = $licencia->pagos()->where('id', '<', $pago->id)->orderByDesc('id')->first();

            $licencia->update([
                'fecha_inicio' => $this->inicioPrevio($licencia, $pago, $anterior)->toDateString(),
                'fecha_vencimiento' => $pago->fecha_vencimiento_anterior->toDateString(),
            ]);

            $pago->delete();
        });

        $this->cerrarEliminar();
        $this->dispatch('pago-guardado');

        Flux::toast(
            heading: 'Pago anulado',
            text: "La licencia {$licencia->codigo_licencia} vuelve a vencer el {$pago->fecha_vencimiento_anterior->format('d/m/Y')}.",
            variant: 'success',
        );
    }

    private function motivoNoAnulable(LicenciaPago $pago): ?string
    {
        if ($pago->fecha_vencimiento_anterior === null) {
            return 'Es el pago de la venta / activación. Para deshacerla, da de baja la licencia.';
        }

        $ultimo = LicenciaPago::where('licencia_id', $pago->licencia_id)->max('id');

        if ((int) $ultimo !== $pago->id) {
            return 'Solo se puede anular la última renovación de la licencia. Anula primero las posteriores.';
        }

        return null;
    }

    /**
     * Inicio del período al que vuelve la licencia. Si el pago anterior fue
     * una renovación, su fecha_vencimiento_anterior es ese inicio. Si fue la
     * venta, el inicio original no quedó guardado: se calcula restando un
     * período (o, si es personalizada, se usa el día de ese primer pago).
     */
    private function inicioPrevio(Licencias $licencia, LicenciaPago $pago, ?LicenciaPago $anterior): CarbonInterface
    {
        if ($anterior?->fecha_vencimiento_anterior) {
            return $anterior->fecha_vencimiento_anterior->copy();
        }

        $fin = $pago->fecha_vencimiento_anterior->copy();

        return match ($licencia->periodicidad) {
            'M' => $fin->subMonthNoOverflow(),
            'A' => $fin->subYearNoOverflow(),
            default => $anterior ? $anterior->fecha_pago->copy()->startOfDay() : $fin,
        };
    }

    private function cerrarEliminar(): void
    {
        $this->modal('confirmar-eliminar-pago')->close();
        $this->reset(['eliminar_id', 'eliminar_detalle', 'eliminar_vuelve_a']);
    }

    // ---- Ayudas ----

    private function implementacionCobrada(): float
    {
        return $this->implementacion && is_numeric($this->implementacion_monto)
            ? round((float) $this->implementacion_monto, 2)
            : 0.0;
    }

    /** Total del pago = período + implementación (si se cobra). */
    private function total(): float
    {
        $periodo = is_numeric($this->monto) ? (float) $this->monto : 0.0;

        return round($periodo + $this->implementacionCobrada(), 2);
    }

    private function dinero(float $valor): string
    {
        return number_format($valor, 2, '.', '');
    }

    private function licencia(): ?Licencias
    {
        return filled($this->licencia_id) ? Licencias::with('empresa')->find((int) $this->licencia_id) : null;
    }

    /** Hoy: con la hora actual. Otro día: a mediodía (no se sabe la hora real del pago). */
    private function fechaConHora(string $fecha): CarbonInterface
    {
        $dia = Carbon::parse($fecha);

        return $dia->isToday() ? now() : $dia->setTime(12, 0);
    }

    private function describir(LicenciaPago $pago): string
    {
        $empresa = $pago->licencia?->empresa?->nombre_comercial ?? '—';
        $tipo = $pago->fecha_vencimiento_anterior ? 'Renovación' : 'Venta / activación';

        return "{$tipo} · {$pago->licencia?->codigo_licencia} · {$empresa} · del {$pago->fecha_pago->format('d/m/Y')}";
    }

    /** Licencias que se pueden pagar ahora: vigentes o por vencer, sin vencer. */
    private function opcionesLicencias(): array
    {
        return Licencias::with('empresa')
            ->whereIn('estado', ['V', 'X'])
            ->whereDate('fecha_vencimiento', '>=', today())
            ->orderBy('fecha_vencimiento')
            ->get()
            ->map(fn (Licencias $l) => [
                'value' => $l->id,
                'label' => ($l->codigo_licencia ?? "#{$l->id}") . ' — ' . ($l->empresa?->nombre_comercial ?? '—'),
                'badge' => 'Vence ' . $l->fecha_vencimiento->format('d/m/Y'),
                'color' => $l->estado === 'X' ? 'amber' : 'green',
            ])
            ->all();
    }

    private function autorizar(string $permiso): bool
    {
        if (Gate::allows($permiso)) {
            return true;
        }

        Flux::toast(heading: 'Sin permiso', text: 'No tienes permiso para realizar esta acción.', variant: 'danger');

        return false;
    }

    public function render()
    {
        $licencia = $this->pago_id === null ? $this->licencia() : null;
        $nuevoFin = null;

        if ($licencia && ($licencia->periodicidad !== 'P' || $this->renovar_hasta !== '')) {
            try {
                $nuevoFin = $licencia->periodoRenovacion($this->renovar_hasta)[1];
            } catch (\Throwable) {
                $nuevoFin = null; // fecha a medio escribir
            }
        }

        return view('livewire.pagos.pagos', [
            'opcionesLicencias' => $this->pago_id === null ? $this->opcionesLicencias() : [],
            'licenciaElegida' => $licencia,
            'nuevoVencimiento' => $nuevoFin,
            'totalPago' => $this->total(),
        ]);
    }
}

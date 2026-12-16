<?php

namespace App\Livewire\Licencias;

use App\Models\Empresa\Empresa;
use App\Models\Licencias\Licencias as ModelsLicencias;
use App\Models\Plan\Plan;
use App\Models\TipoUsuario\TipoUsuario;
use App\Services\AccesoEmpresa;
use Flux\Flux;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Livewire\Attributes\Locked;
use Livewire\Attributes\On;
use Livewire\Component;

class Licencias extends Component
{
    // I have not failed. I've just found 10,000 ways that won't work. - Thomas Edison

    /**
     * Null = se está creando una licencia nueva.
     * Con valor = se está editando la licencia con ese id.
     *
     * #[Locked]: sin esto, cualquiera podría cambiar este id desde el
     * navegador y hacer que "Guardar cambios" edite OTRA licencia.
     */
    #[Locked]
    public ?int $licencia_id = null;

    public ?int $empresa_id = null;

    public ?int $plan_id = null;

    public string $estado_inicial = 'V';

    public string $start_date = '';

    public string $end_date = '';

    public string $periodicidad = '';

    /**
     * Sin tipo a propósito: si el vendedor borra el campo numérico, el
     * navegador manda '' y una propiedad `float` estricta lanzaría error.
     * Siempre se lee con (float) y se valida como numérico.
     */
    public $descuento = 0;

    public string $observaciones = '';

    /**
     * Implementación (costo aparte por la puesta en marcha).
     *   $implementacion        switch: la licencia tiene implementación.
     *   $implementacion_monto  precio en USD (sin tipo por la misma razón que $descuento).
     *   $implementacion_unica  marcado: se cobra solo en el primer pago;
     *                          sin marcar: se cobra en cada pago (va sumada en el monto).
     */
    public bool $implementacion = false;

    public $implementacion_monto = '';

    public bool $implementacion_unica = true;

    public string $codigo_actual = '';

    /**
     * tipo_usuario_id => cantidad.
     *
     * SOLO cantidades. Los precios no viven aquí: todo lo que está en una
     * propiedad pública viaja al navegador y se puede leer en la pestaña
     * Network. Los precios se calculan en el servidor (tiposConPrecio()).
     *
     * @var array<int, int>
     */
    public array $cantidades = [];

    // ---- Modal de baja ----

    #[Locked]
    public ?int $baja_id = null;

    public string $baja_codigo = '';

    // ---- Modal de renovación ----

    #[Locked]
    public ?int $renovar_id = null;

    public string $renovar_codigo = '';

    /** Solo se usa si la licencia es de periodicidad personalizada. */
    public string $renovar_hasta = '';

    // ---- Modal de activación / reactivación ----

    #[Locked]
    public ?int $activar_id = null;

    #[Locked]
    public bool $activar_reactivar = false;

    public string $activar_codigo = '';

    // ---- Modal de historial de pagos (se abre desde la tabla o desde edición) ----

    #[Locked]
    public ?int $pagos_licencia_id = null;

    public string $pagos_codigo = '';

    /** @var array<int, array{fecha_pago:string, monto:float, tipo:string, registrado_por:?string}> */
    public array $historialPagos = [];

    // ---- Recibo: se muestra después de un pago real (venta nueva, activación o renovación) ----

    /** @var array{codigo:string, empresa:string, tipo:string, monto:float, fecha_inicio:string, fecha_fin:string}|null */
    public ?array $recibo = null;

    public function mount(): void
    {
        Gate::authorize('beta.licenses.index');

        $this->cargarCantidades();
    }

    /**
     * Reglas de validación. Se llama tanto desde guardar() como desde el
     * hook de validación en vivo, para no duplicarlas en dos lugares.
     * estado_inicial solo se valida al crear: en edición ese campo ni se
     * muestra (el estado se cambia con "Dar de baja"/"Activar").
     */
    private function reglas(bool $editando): array
    {
        $reglas = [
            'empresa_id' => ['required', 'exists:empresas,id'],
            'plan_id' => ['required', 'exists:plans,id'],
            // Al crear, el inicio no puede ser anterior a hoy; al editar sí (la licencia ya existía).
            'start_date' => $editando
                ? ['required', 'date']
                : ['required', 'date', 'after_or_equal:today'],
            // Al crear, el vencimiento no puede ser menor que inicio + 1 mes / 1 año (ver getMinEndDateProperty).
            'end_date' => $editando
                ? ['required', 'date', 'after:start_date']
                : ['required', 'date', 'after_or_equal:' . $this->minEndDate],
            'periodicidad' => ['required', 'in:M,A,P'],
            'descuento' => ['nullable', 'numeric', 'min:0'],
            'implementacion_monto' => [Rule::requiredIf($this->implementacion), 'nullable', 'numeric', 'min:0.01'],
        ];

        if (! $editando) {
            $reglas['estado_inicial'] = ['required', 'in:V,P'];
        }

        return $reglas;
    }

    /**
     * Validación en tiempo real: se dispara cada vez que el valor de un campo
     * con wire:model.live cambia (ver el blade).
     */
    public function updated(string $property): void
    {
        $this->validarCampo($property);
    }

    protected function messages(): array
    {
        $minimo = match ($this->periodicidad) {
            'M' => 'un mes',
            'A' => 'un año',
            default => 'un día',
        };

        return [
            'start_date.after_or_equal' => 'La fecha de inicio no puede ser anterior a hoy.',
            'end_date.after_or_equal' => "El vencimiento debe ser al menos {$minimo} después del inicio ({$this->fechaMinima()}).",
            'implementacion_monto.required' => 'Indica el precio de la implementación.',
            'implementacion_monto.numeric' => 'Escribe un monto válido.',
            'implementacion_monto.min' => 'El precio de la implementación debe ser mayor a 0.',
        ];
    }

    /** Fecha mínima de vencimiento en formato legible (d/m/Y), para los mensajes de error. */
    private function fechaMinima(): string
    {
        return Carbon::parse($this->minEndDate)->format('d/m/Y');
    }

    /** start_date como Carbon, o null si está vacío o no es una fecha válida. */
    private function fechaInicio(): ?Carbon
    {
        if ($this->start_date === '') {
            return null;
        }

        try {
            return Carbon::createFromFormat('Y-m-d', $this->start_date)->startOfDay();
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * Mensual y Anual: el vencimiento se calcula solo a partir del inicio
     * (sin pasarse de fin de mes: 31/01 + 1 mes = 28/02). Personalizada: lo elige el
     * usuario, pero tiene que ser posterior al inicio.
     */
    private function recalcularVencimiento(): void
    {
        $inicio = $this->fechaInicio();

        if (! $inicio) {
            $this->end_date = '';
        } elseif ($this->periodicidad === 'M') {
            $this->end_date = $inicio->copy()->addMonthNoOverflow()->format('Y-m-d');
        } elseif ($this->periodicidad === 'A') {
            $this->end_date = $inicio->copy()->addYearNoOverflow()->format('Y-m-d');
        } elseif ($this->end_date !== '' && $this->end_date <= $inicio->format('Y-m-d')) {
            $this->end_date = '';
        }

        $this->resetValidation('end_date');
    }

    public function updatedStartDate(): void
    {
        $this->recalcularVencimiento();
    }

    public function updatedPeriodicidad(): void
    {
        $this->recalcularVencimiento();
    }

    /**
     * Valida UN solo campo, sin esperar a "Guardar". La llaman updated()
     * (el valor cambió) y wire:blur (el usuario salió del campo, aunque no
     * haya cambiado nada: Livewire no manda valores sin cambios, pero una
     * acción sí se manda siempre). El nombre llega del navegador, por eso
     * solo se acepta si está en las reglas. Si se está editando,
     * "estado_inicial" no está en las reglas de ese modo y se ignora.
     */
    public function validarCampo(string $campo): void
    {
        $reglas = $this->reglas($this->licencia_id !== null);

        if (array_key_exists($campo, $reglas)) {
            $this->validateOnly($campo, $reglas);
        }
    }

    /**
     * Se dispara solo con "Estado inicial" (Vigente/En proceso), porque
     * decide si hace falta al menos un usuario. Actualiza el aviso de
     * "detalle" al instante, sin esperar a "Guardar".
     */
    public function updatedEstadoInicial(): void
    {
        $this->refrescarErrorDetalle();
    }

    /**
     * Al cambiar de plan puede cambiar el mínimo de usuarios que se exige:
     * se actualiza el aviso al instante.
     */
    public function updatedPlanId(): void
    {
        $this->refrescarErrorDetalle();
    }

    /**
     * Al apagar el switch de implementación se limpia el precio y su error;
     * al encenderlo, el check de "cobro una sola vez" arranca marcado.
     */
    public function updatedImplementacion(bool $valor): void
    {
        if (! $valor) {
            $this->implementacion_monto = '';
            $this->resetValidation('implementacion_monto');
        } else {
            $this->implementacion_unica = true;
        }
    }

    /**
     * Mínimo de usuarios que exige el plan elegido (plans.cantidad_min).
     * 0 = el plan no exige mínimo.
     */
    private function minimoUsuarios(): int
    {
        return $this->plan_id
            ? max((int) (Plan::whereKey($this->plan_id)->value('cantidad_min') ?? 0), 0)
            : 0;
    }

    /**
     * Cuántos usuarios hacen falta para que una licencia Vigente / Por vencer
     * sea válida: siempre al menos 1, o el mínimo del plan si es mayor.
     */
    private function minimoRequerido(): int
    {
        return max(1, $this->minimoUsuarios());
    }

    /**
     * Quita (o deja) el error de "falta al menos un usuario" apenas
     * cambia la cantidad o el estado — así el aviso desaparece en cuanto
     * se corrige, sin que el usuario tenga que volver a apretar Guardar.
     */
    private function refrescarErrorDetalle(): void
    {
        if (! $this->getErrorBag()->has('detalle')) {
            return;
        }

        $editando = $this->licencia_id !== null;
        $estadoRelevante = $editando
            ? ModelsLicencias::find($this->licencia_id)?->estado
            : $this->estado_inicial;

        $necesitaUsuarios = in_array($estadoRelevante, ['V', 'X'], true);
        $tieneUsuarios = array_sum($this->cantidades) >= $this->minimoRequerido();

        if (! $necesitaUsuarios || $tieneUsuarios) {
            $this->resetErrorBag('detalle');
        }
    }

    /**
     * Nada de esto reemplaza la validación de guardar() (que revisa TODO,
     * incluida la regla de "una sola licencia activa por empresa", antes
     * de tocar la base de datos) — esto solo decide si el botón se deja
     * presionar, para "impedir el avance" mientras falte algo básico.
     */
    public function getPuedeGuardarProperty(): bool
    {
        $editando = $this->licencia_id !== null;
        $estadoRelevante = $editando
            ? ModelsLicencias::find($this->licencia_id)?->estado
            : $this->estado_inicial;

        $basicosCompletos = $this->empresa_id
            && $this->plan_id
            && $this->periodicidad !== ''
            && $this->start_date !== ''
            && $this->end_date !== '';

        $usuariosOk = ! in_array($estadoRelevante, ['V', 'X'], true)
            || array_sum($this->cantidades) >= $this->minimoRequerido();

        // Con el switch de implementación encendido, el precio es obligatorio.
        $implementacionOk = ! $this->implementacion
            || ! $this->puedeEditarImplementacion()
            || (float) $this->implementacion_monto > 0;

        return $basicosCompletos && $usuariosOk && $implementacionOk && $this->getErrorBag()->isEmpty();
    }

    /**
     * Arma $cantidades con los tipos de usuario activos (más los que ya
     * tenga la licencia, aunque hoy estén desactivados en el catálogo).
     * Sin licencia, todo queda en 0.
     */
    private function cargarCantidades(?ModelsLicencias $licencia = null): void
    {
        $enLicencia = $licencia
            ? $licencia->detalleUsuarios->pluck('cantidad', 'tipo_usuario_id')
            : collect();

        $this->cantidades = TipoUsuario::query()
            ->where(fn($q) => $q->where('activo', 1)->orWhereIn('id', $enLicencia->keys()->all()))
            ->orderBy('id')
            ->pluck('id')
            ->mapWithKeys(fn($id) => [$id => (int) ($enLicencia[$id] ?? 0)])
            ->all();
    }

    /**
     * Botón "+ Nueva licencia". Resetea todo por si el modal quedó con
     * datos de una edición anterior.
     */
    public function nuevo(): void
    {
        $this->reset(['licencia_id', 'codigo_actual', 'empresa_id', 'plan_id', 'estado_inicial', 'start_date', 'end_date', 'periodicidad', 'descuento', 'observaciones', 'implementacion', 'implementacion_monto', 'implementacion_unica']);
        $this->cargarCantidades();
        $this->resetErrorBag();
    }

    /**
     * Lo dispara LicenciasTabla cuando el usuario hace clic en "Editar".
     *
     * Este método se puede invocar desde el navegador aunque el botón
     * esté oculto, así que el permiso se valida aquí, en el servidor.
     */
    #[On('editar-licencia')]
    public function abrirEdicion(int $id): void
    {
        if (! $this->autorizar('beta.licenses.edit')) {
            return;
        }

        $licencia = ModelsLicencias::with('detalleUsuarios')->findOrFail($id);

        if (in_array($licencia->estado, ['N', 'C'], true)) {
            Flux::toast(
                heading: 'No se puede editar',
                text: "La licencia {$licencia->codigo_licencia} está Vencida o Cancelada.",
                variant: 'warning',
            );

            return;
        }

        $this->licencia_id = $licencia->id;
        $this->empresa_id = $licencia->empresa_id;
        $this->plan_id = $licencia->plan_id;
        $this->start_date = $licencia->fecha_inicio->format('Y-m-d');
        $this->end_date = $licencia->fecha_vencimiento->format('Y-m-d');
        $this->periodicidad = $licencia->periodicidad;
        $this->codigo_actual = (string) $licencia->codigo_licencia;

        // Lo que el usuario no tiene permiso de ver NO se carga en
        // propiedades públicas (viajaría al navegador aunque no se pinte).
        $this->descuento = Gate::allows('beta.licenses.descuento.ver') ? (float) $licencia->descuento : 0;
        $this->observaciones = Gate::allows('beta.licenses.observaciones.ver') ? (string) $licencia->observaciones : '';

        // La implementación se ve con el permiso de precios (igual que plan y usuarios).
        if (Gate::allows('beta.licenses.precios.ver')) {
            $this->implementacion = (float) $licencia->implementacion > 0;
            $this->implementacion_monto = $this->implementacion ? (float) $licencia->implementacion : '';
            $this->implementacion_unica = (bool) $licencia->implementacion_unica;
        }

        $this->cargarCantidades($licencia);

        $this->resetErrorBag();
        $this->modal('nueva-licencia')->show();
    }

    /**
     * Abre el historial de pagos de una licencia. Sirve para las dos
     * entradas: el botón de la tabla (evento reenviado) y el link dentro
     * del propio formulario de edición (llamada directa).
     */
    #[On('ver-pagos-licencia')]
    public function verPagos(int $id): void
    {
        if (! $this->autorizar('beta.pagos.index')) {
            return;
        }

        $licencia = ModelsLicencias::findOrFail($id);

        $this->pagos_licencia_id = $licencia->id;
        $this->pagos_codigo = (string) $licencia->codigo_licencia;

        $this->historialPagos = $licencia->pagos()
            ->with('registradoPor')
            ->orderByDesc('fecha_pago')
            ->get()
            ->map(fn($pago) => [
                'fecha_pago' => $pago->fecha_pago->format('d/m/Y H:i'),
                'monto' => (float) $pago->monto,
                // Sin fecha_vencimiento_anterior = fue el pago de la venta
                // inicial (lo registra guardar()/activar()), no una renovación.
                'tipo' => $pago->fecha_vencimiento_anterior ? 'Renovación' : 'Venta / activación',
                'registrado_por' => $pago->registradoPor?->name,
            ])
            ->all();

        $this->modal('ver-pagos')->show();
    }

    /**
     * Arma y guarda el registro de pago inicial (venta nueva o activación
     * desde "En proceso"), y prepara los datos para mostrar el recibo.
     * No hace commit por su cuenta: se llama dentro de la transacción de
     * quien la use.
     */
    private function registrarPagoInicial(ModelsLicencias $licencia, string $tipo): void
    {
        // Primer pago: el monto del período + la implementación de cobro único.
        $monto = $licencia->montoPrimerPago();

        $licencia->pagos()->create([
            'fecha_pago' => now(),
            'monto' => $monto,
            // Parte del monto que es implementación (en el primer pago siempre va, sea única o no).
            'implementacion' => (float) $licencia->implementacion,
            'fecha_vencimiento_anterior' => null,
            'fecha_vencimiento_nueva' => $licencia->fecha_vencimiento,
            'registrado_por' => Auth::id(),
        ]);

        $this->recibo = [
            'codigo' => $licencia->codigo_licencia,
            'empresa' => $licencia->empresa?->nombre_comercial ?? '—',
            'tipo' => $tipo,
            'monto' => $monto,
            'implementacion' => (float) $licencia->implementacion,
            'implementacion_unica' => (bool) $licencia->implementacion_unica,
            'fecha_inicio' => $licencia->fecha_inicio->format('d/m/Y'),
            'fecha_fin' => $licencia->fecha_vencimiento->format('d/m/Y'),
        ];
    }

    public function cerrarRecibo(): void
    {
        $this->modal('recibo-pago')->close();
        $this->recibo = null;
    }

    public function incrementar(int $tipoId): void
    {
        if (array_key_exists($tipoId, $this->cantidades)) {
            $this->cantidades[$tipoId]++;
        }

        $this->refrescarErrorDetalle();
    }

    public function decrementar(int $tipoId): void
    {
        if (array_key_exists($tipoId, $this->cantidades) && $this->cantidades[$tipoId] > 0) {
            $this->cantidades[$tipoId]--;
        }

        $this->refrescarErrorDetalle();
    }

    /**
     * Fecha de vencimiento más temprana que se puede elegir.
     * Al crear: inicio + 1 mes (Mensual), + 1 año (Anual) o + 1 día (Personalizada).
     * Al editar solo se exige que sea posterior al inicio (hay licencias viejas con otros plazos).
     */
    public function getMinEndDateProperty(): string
    {
        $inicio = $this->fechaInicio() ?? today();

        if ($this->licencia_id === null) {
            if ($this->periodicidad === 'M') {
                return $inicio->copy()->addMonthNoOverflow()->format('Y-m-d');
            }

            if ($this->periodicidad === 'A') {
                return $inicio->copy()->addYearNoOverflow()->format('Y-m-d');
            }
        }

        return $inicio->copy()->addDay()->format('Y-m-d');
    }

    /**
     * Vista previa de cuál sería el próximo código (solo aplica cuando
     * se está creando; en edición se muestra el código ya existente).
     */
    public function getProximoCodigoProperty(): string
    {
        $siguienteId = (ModelsLicencias::max('id') ?? 0) + 1;

        return 'L' . str_pad((string) $siguienteId, 4, '0', STR_PAD_LEFT);
    }

    /**
     * Tipos de usuario con su precio efectivo y la cantidad elegida.
     *
     * Precio efectivo:
     *   - si el tipo ya estaba en la licencia que se edita, el precio con
     *     el que se vendió entonces (no el actual del catálogo);
     *   - si es nuevo, el precio actual del catálogo.
     *
     * Incluye los tipos activos y los que la licencia ya tenía, para que
     * al guardar una edición nunca se borre por error un tipo que quedó
     * desactivado en el catálogo.
     *
     * @return array<int, array{id:int, codigo:string, nombre:string, precio:float, cantidad:int}>
     */
    private function tiposConPrecio(): array
    {
        $aplicados = $this->licencia_id
            ? (ModelsLicencias::find($this->licencia_id)?->detalleUsuarios()->pluck('precio_unitario_aplicado', 'tipo_usuario_id') ?? collect())
            : collect();

        return TipoUsuario::query()
            ->where(fn($q) => $q->where('activo', 1)->orWhereIn('id', $aplicados->keys()->all()))
            ->orderBy('id')
            ->get()
            ->map(fn(TipoUsuario $tipo) => [
                'id' => $tipo->id,
                'codigo' => $tipo->codigo,
                'nombre' => $tipo->nombre,
                'precio' => (float) ($aplicados[$tipo->id] ?? $tipo->precio_unitario),
                'cantidad' => (int) ($this->cantidades[$tipo->id] ?? 0),
            ])
            ->all();
    }

    /**
     * Único lugar donde se calcula el monto. La vista solo lo muestra.
     *
     * @param  array<int, array{id:int, codigo:string, nombre:string, precio:float, cantidad:int}>  $tipos
     *   monto_periodo  lo que se cobra en cada período (se guarda en licencias.monto y
     *                  es lo que cobra cada renovación): plan + usuarios − descuento,
     *                  + implementación solo si NO es de cobro único.
     *   total          lo que se cobra en el PRIMER pago: monto_periodo + implementación
     *                  de cobro único (si la tiene).
     *
     * @return array{plan_nombre:?string, plan_monto:float, subtotal_usuarios:float, descuento:float, implementacion:float, implementacion_unica:bool, monto_periodo:float, total:float, cantidad_total:int, minimo_usuarios:int, faltan:int}
     */
    private function calcular(array $tipos): array
    {
        $plan = $this->plan_id ? Plan::find($this->plan_id) : null;
        $planMonto = (float) ($plan->monto ?? 0);
        $subtotal = (float) collect($tipos)->sum(fn(array $t) => $t['cantidad'] * $t['precio']);
        $descuento = $this->descuentoEfectivo();
        $cantidadTotal = (int) collect($tipos)->sum('cantidad');
        $minimo = max((int) ($plan->cantidad_min ?? 0), 0);
        [$implementacion, $unica] = $this->implementacionEfectiva();

        $montoPeriodo = max($planMonto + $subtotal + ($unica ? 0 : $implementacion) - $descuento, 0);

        return [
            'plan_nombre' => $plan?->nombre,
            'plan_monto' => $planMonto,
            'subtotal_usuarios' => $subtotal,
            'descuento' => $descuento,
            'implementacion' => $implementacion,
            'implementacion_unica' => $unica,
            'monto_periodo' => $montoPeriodo,
            'total' => $montoPeriodo + ($unica ? $implementacion : 0),
            'cantidad_total' => $cantidadTotal,
            'minimo_usuarios' => $minimo,
            'faltan' => max($minimo - $cantidadTotal, 0),
        ];
    }

    /**
     * La implementación ya no se puede cambiar cuando la licencia tuvo su
     * primer pago (venta Vigente o activación): ya se cobró.
     */
    private function implementacionBloqueada(): bool
    {
        return $this->licencia_id !== null
            && ModelsLicencias::whereKey($this->licencia_id)->first()?->pagos()->exists();
    }

    /**
     * Quién puede tocar la implementación: quien ve precios, y mientras no
     * se haya cobrado.
     */
    private function puedeEditarImplementacion(): bool
    {
        return Gate::allows('beta.licenses.precios.ver') && ! $this->implementacionBloqueada();
    }

    /**
     * La implementación que realmente cuenta: [monto, es de cobro único].
     * Si no se puede editar, se usa la que la licencia ya tiene guardada
     * (al crear sin permiso: sin implementación).
     *
     * @return array{0: float, 1: bool}
     */
    private function implementacionEfectiva(): array
    {
        if ($this->puedeEditarImplementacion()) {
            return $this->implementacion
                ? [max((float) $this->implementacion_monto, 0), $this->implementacion_unica]
                : [0.0, true];
        }

        $licencia = $this->licencia_id ? ModelsLicencias::find($this->licencia_id) : null;

        return $licencia
            ? [(float) $licencia->implementacion, (bool) $licencia->implementacion_unica]
            : [0.0, true];
    }

    /**
     * Empresas a las que se les puede vender una licencia: las que están en
     * demo (trial_ends_at) o sin licencia (con_licencia = 0). Al editar se
     * incluye también la empresa de la licencia, aunque ya la tenga.
     *
     * Formato de <x-select-buscador>: value, label y badge opcional.
     *
     * @return array<int, array{value:int, label:string, badge:?string, color:?string}>
     */
    private function opcionesEmpresas(): array
    {
        $actual = $this->licencia_id
            ? ModelsLicencias::whereKey($this->licencia_id)->value('empresa_id')
            : null;

        return Empresa::query()
            ->where(fn($q) => $q->whereNotNull('trial_ends_at')
                ->orWhere('con_licencia', '0')
                ->orWhereNull('con_licencia')
                ->when($actual, fn($q) => $q->orWhere('id', $actual)))
            ->orderByRaw('trial_ends_at IS NULL') // demos primero
            ->orderBy('razon_social')
            ->get(['id', 'razon_social', 'con_licencia', 'trial_ends_at'])
            ->map(function (Empresa $empresa) {
                [$badge, $color] = match (true) {
                    $empresa->trial_ends_at !== null => ['Demo', 'blue'],
                    $empresa->con_licencia !== '1' => ['Sin licencia', 'amber'],
                    default => [null, null], // la empresa de la licencia que se edita
                };

                return [
                    'value' => $empresa->id,
                    'label' => (string) $empresa->razon_social,
                    'badge' => $badge,
                    'color' => $color,
                ];
            })
            ->all();
    }

    /** ¿Se le puede vender una licencia nueva a esta empresa? (demo o sin licencia) */
    private function empresaDisponible(int $empresaId): bool
    {
        return Empresa::whereKey($empresaId)
            ->where(fn($q) => $q->whereNotNull('trial_ends_at')
                ->orWhere('con_licencia', '0')
                ->orWhereNull('con_licencia'))
            ->exists();
    }

    /**
     * Aplicar un descuento exige poder verlo: si pudiera aplicar sin ver,
     * el campo llegaría vacío y al guardar borraría el descuento existente.
     */
    private function puedeAplicarDescuento(): bool
    {
        return Gate::allows('beta.licenses.descuento.aplicar') && Gate::allows('beta.licenses.descuento.ver');
    }

    /**
     * El descuento que realmente cuenta para el cálculo.
     * Sin permiso para aplicarlo, se ignora lo que llegue del formulario:
     * en edición se conserva el que la licencia ya tenía; en creación, 0.
     */
    private function descuentoEfectivo(): float
    {
        if ($this->puedeAplicarDescuento()) {
            return max((float) $this->descuento, 0);
        }

        return $this->licencia_id
            ? (float) (ModelsLicencias::whereKey($this->licencia_id)->value('descuento') ?? 0)
            : 0.0;
    }

    public function guardar(): void
    {
        $editando = $this->licencia_id !== null;

        if (! $this->autorizar($editando ? 'beta.licenses.edit' : 'beta.licenses.create')) {
            return;
        }

        $this->validate($this->reglas($editando));

        $licenciaActual = $editando ? ModelsLicencias::findOrFail($this->licencia_id) : null;

        if ($licenciaActual && in_array($licenciaActual->estado, ['N', 'C'], true)) {
            Flux::toast(
                heading: 'No se puede editar',
                text: 'Una licencia Vencida o Cancelada ya no se puede modificar.',
                variant: 'warning',
            );

            return;
        }

        // Estado "vivo" a validar: al crear, el que eligió el vendedor;
        // al editar, el que la licencia ya tiene.
        $estadoRelevante = $licenciaActual?->estado ?? $this->estado_inicial;

        $tipos = $this->tiposConPrecio();
        $calculo = $this->calcular($tipos);

        if (in_array($estadoRelevante, ['V', 'X'], true) && $calculo['cantidad_total'] < $this->minimoRequerido()) {
            $minimo = $this->minimoUsuarios();

            $this->addError('detalle', $minimo > 1
                ? "Este plan necesita mínimo {$minimo} usuarios (ahora tienes {$calculo['cantidad_total']})."
                : 'Una licencia Vigente o Por vencer necesita al menos un usuario.');

            return;
        }

        // En edición manda la empresa de la licencia, no lo que diga el formulario.
        $empresaId = $licenciaActual?->empresa_id ?? $this->empresa_id;

        // Al crear, solo empresas en demo o sin licencia (lo mismo que lista el select).
        if (! $licenciaActual && ! $this->empresaDisponible((int) $empresaId)) {
            $this->addError('empresa_id', 'Esta empresa ya tiene licencia: elige una empresa en demo o sin licencia.');

            return;
        }

        $otraActiva = ModelsLicencias::where('empresa_id', $empresaId)
            ->whereIn('estado', ['V', 'X', 'P'])
            ->when($licenciaActual, fn($q) => $q->where('id', '!=', $licenciaActual->id))
            ->exists();

        if ($otraActiva) {
            $this->addError('empresa_id', 'Esta empresa ya tiene otra licencia activa.');

            return;
        }

        // Todo o nada: si falla el detalle, no queda una licencia huérfana.
        DB::transaction(function () use ($licenciaActual, $tipos, $calculo, $empresaId) {
            $datos = [
                'plan_id' => $this->plan_id,
                'fecha_inicio' => $this->start_date,
                'fecha_vencimiento' => $this->end_date,
                'periodicidad' => $this->periodicidad,
                'descuento' => $calculo['descuento'],
                'implementacion' => $calculo['implementacion'],
                'implementacion_unica' => $calculo['implementacion_unica'],
                // Monto de cada período (lo que cobran las renovaciones). El primer
                // pago suma además la implementación de cobro único (registrarPagoInicial).
                'monto' => $calculo['monto_periodo'],
            ];

            // Sin permiso para ver observaciones, tampoco se escriben ni se pisan.
            if (Gate::allows('beta.licenses.observaciones.ver')) {
                $datos['observaciones'] = $this->observaciones;
            }

            if ($licenciaActual) {
                $licenciaActual->update($datos);
                $licencia = $licenciaActual;
            } else {
                $licencia = ModelsLicencias::create($datos + [
                    'empresa_id' => $empresaId,
                    'moneda' => 'USD',
                    'estado' => $this->estado_inicial,
                    'vendedor_id' => Auth::id(),
                ]);

                // El código real se asigna DESPUÉS del insert, con el id que
                // MySQL ya le dio a esta fila: nunca puede chocar con otro.
                $licencia->codigo_licencia = 'L' . str_pad((string) $licencia->id, 4, '0', STR_PAD_LEFT);
                $licencia->save();

                // La venta nace Vigente: ya hay dinero de por medio, así que
                // queda registrada como el primer pago de esta licencia.
                if ($licencia->estado === 'V') {
                    $this->registrarPagoInicial($licencia, 'Venta nueva');
                }
            }

            // Sincroniza el detalle (igual al crear que al editar): guarda o
            // actualiza los tipos con cantidad > 0 y borra los que quedaron en 0.
            $conservados = [];

            foreach ($tipos as $tipo) {
                if ($tipo['cantidad'] > 0) {
                    $fila = $licencia->detalleUsuarios()->updateOrCreate(
                        ['tipo_usuario_id' => $tipo['id']],
                        ['cantidad' => $tipo['cantidad'], 'precio_unitario_aplicado' => $tipo['precio']]
                    );
                    $conservados[] = $fila->id;
                }
            }

            $licencia->detalleUsuarios()->whereNotIn('id', $conservados)->delete();

            // Licencia Vigente: la empresa puede entrar al CMMS (y si estaba
            // inactiva por un vencimiento anterior, se reactiva; si era demo,
            // deja de serlo). En proceso no da acceso todavía.
            if (in_array($licencia->estado, ['V', 'X'], true)) {
                AccesoEmpresa::otorgar($licencia);
            }
        });

        $this->modal('nueva-licencia')->close();
        $this->dispatch('licencia-creada');

        if ($this->recibo) {
            $this->modal('recibo-pago')->show();
        }

        $this->nuevo();
    }

    // =====================================================================
    // RENOVAR: el pago llega antes de vencer.
    // La fecha de vencimiento pasa a ser la fecha de inicio y la nueva fecha
    // de vencimiento se calcula según la periodicidad. Cada renovación
    // queda en licencia_pagos, y de ahí sale el "Renovada" de la tabla.
    // Si la licencia YA venció, no se renueva: se crea una licencia nueva.
    // =====================================================================

    #[On('confirmar-renovacion')]
    public function confirmarRenovacion(int $id): void
    {
        if (! $this->autorizar('beta.licenses.renovar')) {
            return;
        }

        $licencia = ModelsLicencias::findOrFail($id);

        if ($mensaje = $this->motivoNoRenovable($licencia)) {
            Flux::toast(heading: 'No se puede renovar', text: $mensaje, variant: 'warning');

            return;
        }

        $this->renovar_id = $licencia->id;
        $this->renovar_codigo = (string) $licencia->codigo_licencia;
        $this->renovar_hasta = '';

        $this->resetErrorBag();
        $this->modal('confirmar-renovacion')->show();
    }

    public function renovar(): void
    {
        if (! $this->renovar_id) {
            return;
        }

        if (! $this->autorizar('beta.licenses.renovar')) {
            $this->cerrarRenovacion();

            return;
        }

        $licencia = ModelsLicencias::findOrFail($this->renovar_id);

        if ($mensaje = $this->motivoNoRenovable($licencia)) {
            $this->cerrarRenovacion();
            Flux::toast(heading: 'No se puede renovar', text: $mensaje, variant: 'warning');

            return;
        }

        // Personalizada: no hay forma de calcular el período, se pide la fecha.
        if ($licencia->periodicidad === 'P') {
            $this->validate(
                ['renovar_hasta' => ['required', 'date', 'after:' . $licencia->fecha_vencimiento->toDateString()]],
                [
                    'required' => 'Indica hasta cuándo se renueva.',
                    'date' => 'Escribe una fecha válida.',
                    'after' => 'La nueva fecha debe ser posterior al vencimiento actual.',
                ]
            );
        }

        [$inicio, $fin] = $this->periodoRenovacion($licencia);

        DB::transaction(function () use ($licencia, $inicio, $fin) {
            $licencia->pagos()->create([
                'fecha_pago' => now(),
                'monto' => $licencia->monto,
                // licencias.monto ya incluye la implementación cuando NO es de cobro único.
                'implementacion' => $licencia->implementacion_unica ? 0 : (float) $licencia->implementacion,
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

            $this->recibo = [
                'codigo' => $licencia->codigo_licencia,
                'empresa' => $licencia->empresa?->nombre_comercial ?? '—',
                'tipo' => 'Renovación',
                'monto' => (float) $licencia->monto,
                // En una renovación solo se cobra la implementación si NO es de cobro único.
                'implementacion' => $licencia->implementacion_unica ? 0.0 : (float) $licencia->implementacion,
                'implementacion_unica' => (bool) $licencia->implementacion_unica,
                'fecha_inicio' => $inicio->format('d/m/Y'),
                'fecha_fin' => $fin?->format('d/m/Y') ?? '—',
            ];
        });

        $this->cerrarRenovacion();
        $this->dispatch('licencia-creada');
        $this->modal('recibo-pago')->show();
    }

    private function motivoNoRenovable(ModelsLicencias $licencia): ?string
    {
        return $licencia->motivoNoRenovable();
    }

    /** @return array{0: Carbon, 1: ?Carbon} */
    private function periodoRenovacion(ModelsLicencias $licencia): array
    {
        return $licencia->periodoRenovacion($this->renovar_hasta);
    }

    private function cerrarRenovacion(): void
    {
        $this->modal('confirmar-renovacion')->close();
        $this->reset(['renovar_id', 'renovar_codigo', 'renovar_hasta']);
        $this->resetErrorBag();
    }

    // =====================================================================
    // ACTIVAR / REACTIVAR
    //   - En proceso -> Vigente: se cierra el trato.
    //   - Cancelada  -> Vigente: se revierte una baja.
    // Activar le devuelve el acceso al CMMS a la empresa, así que es una
    // acción explícita y con su propio permiso, no algo automático.
    // =====================================================================

    #[On('confirmar-activacion')]
    public function confirmarActivacion(int $id): void
    {
        if (! $this->autorizar('beta.licenses.activar')) {
            return;
        }

        $licencia = ModelsLicencias::findOrFail($id);

        if ($mensaje = $this->motivoNoActivable($licencia)) {
            Flux::toast(heading: 'No se puede activar', text: $mensaje, variant: 'warning');

            return;
        }

        $this->activar_id = $licencia->id;
        $this->activar_codigo = (string) $licencia->codigo_licencia;
        $this->activar_reactivar = $licencia->estado === 'C';

        $this->modal('confirmar-activacion')->show();
    }

    public function activar(): void
    {
        if (! $this->activar_id) {
            return;
        }

        if (! $this->autorizar('beta.licenses.activar')) {
            $this->cerrarActivacion();

            return;
        }

        $licencia = ModelsLicencias::findOrFail($this->activar_id);

        if ($mensaje = $this->motivoNoActivable($licencia)) {
            $this->cerrarActivacion();
            Flux::toast(heading: 'No se puede activar', text: $mensaje, variant: 'warning');

            return;
        }

        $reactivada = $this->activar_reactivar;
        $codigo = $this->activar_codigo;

        DB::transaction(function () use ($licencia, $reactivada) {
            $licencia->update(['estado' => 'V']);
            AccesoEmpresa::otorgar($licencia);

            // Activar desde "En proceso" es cuando se cierra la venta: ahí
            // sí hay un primer pago real. Reactivar desde Cancelada NO
            // registra pago por ahora (a confirmar con el negocio).
            if (! $reactivada) {
                $this->registrarPagoInicial($licencia, 'Activación');
            }
        });

        $this->cerrarActivacion();
        $this->dispatch('licencia-creada');

        if ($this->recibo) {
            $this->modal('recibo-pago')->show();

            return;
        }

        Flux::toast(
            heading: $reactivada ? 'Licencia reactivada' : 'Licencia activada',
            text: "La licencia {$codigo} quedó Vigente y la empresa recuperó el acceso al CMMS.",
            variant: 'success',
        );
    }

    private function motivoNoActivable(ModelsLicencias $licencia): ?string
    {
        $codigo = $licencia->codigo_licencia;

        if (! in_array($licencia->estado, ['P', 'C'], true)) {
            return "La licencia {$codigo} ya está activa o vencida.";
        }

        if ($licencia->fecha_vencimiento->lt(today())) {
            return "La licencia {$codigo} ya venció el {$licencia->fecha_vencimiento->format('d/m/Y')}. Crea una licencia nueva.";
        }

        $minimo = max(1, (int) ($licencia->plan?->cantidad_min ?? 0));
        $usuarios = (int) $licencia->detalleUsuarios()->sum('cantidad');

        if ($usuarios < $minimo) {
            return $minimo > 1
                ? "La licencia {$codigo} necesita mínimo {$minimo} usuarios por su plan y tiene {$usuarios}. Edítala y completa los que faltan."
                : "La licencia {$codigo} no tiene usuarios. Edítala y agrega al menos uno.";
        }

        $otraActiva = ModelsLicencias::where('empresa_id', $licencia->empresa_id)
            ->whereIn('estado', ['V', 'X', 'P'])
            ->where('id', '!=', $licencia->id)
            ->exists();

        if ($otraActiva) {
            return 'Esta empresa ya tiene otra licencia activa.';
        }

        return null;
    }

    private function cerrarActivacion(): void
    {
        $this->modal('confirmar-activacion')->close();
        $this->reset(['activar_id', 'activar_reactivar', 'activar_codigo']);
    }

    // =====================================================================
    // DAR DE BAJA (reversible con "Reactivar").
    // Pasa a Cancelada (C), que es un código distinto de Vencida (N), y la
    // empresa pierde el acceso al CMMS.
    // =====================================================================

    /**
     * Lo dispara LicenciasTabla al hacer clic en "Dar de baja".
     * Abre el modal de confirmación; el cambio real ocurre en darDeBaja().
     */
    #[On('confirmar-baja')]
    public function confirmarBaja(int $id): void
    {
        if (! $this->autorizar('beta.licenses.baja')) {
            return;
        }

        $licencia = ModelsLicencias::findOrFail($id);

        if (! in_array($licencia->estado, ['V', 'X', 'P'], true)) {
            Flux::toast(
                heading: 'No se puede dar de baja',
                text: "La licencia {$licencia->codigo_licencia} ya está Vencida o Cancelada.",
                variant: 'warning',
            );

            return;
        }

        $this->baja_id = $licencia->id;
        $this->baja_codigo = (string) $licencia->codigo_licencia;

        $this->modal('confirmar-baja')->show();
    }

    public function darDeBaja(): void
    {
        if (! $this->baja_id) {
            return;
        }

        // Se vuelve a validar aquí: el permiso pudo cambiar mientras el modal
        // estaba abierto, o alguien pudo llamar este método directamente.
        if (! $this->autorizar('beta.licenses.baja')) {
            $this->cerrarBaja();

            return;
        }

        $licencia = ModelsLicencias::findOrFail($this->baja_id);

        if (! in_array($licencia->estado, ['V', 'X', 'P'], true)) {
            $this->cerrarBaja();

            return;
        }

        DB::transaction(function () use ($licencia) {
            $licencia->estado = 'C';
            $licencia->save();

            AccesoEmpresa::suspender($licencia->empresa);
        });

        $codigo = $this->baja_codigo;

        $this->cerrarBaja();
        $this->dispatch('licencia-creada'); // refresca la tabla

        Flux::toast(
            heading: 'Licencia dada de baja',
            text: "La licencia {$codigo} se dio de baja y la empresa quedó sin acceso al CMMS.",
            variant: 'success',
        );
    }

    private function cerrarBaja(): void
    {
        $this->modal('confirmar-baja')->close();
        $this->reset(['baja_id', 'baja_codigo']);
    }

    /**
     * true si el usuario tiene el permiso; si no, avisa con un toast y
     * devuelve false para que el método que llamó se detenga.
     */
    private function autorizar(string $permiso): bool
    {
        if (Gate::allows($permiso)) {
            return true;
        }

        Flux::toast(
            heading: 'Sin permiso',
            text: 'No tienes permiso para realizar esta acción.',
            variant: 'danger',
        );

        return false;
    }

    public function render()
    {
        $tipos = $this->tiposConPrecio();

        $verPrecios = Gate::allows('beta.licenses.precios.ver');
        $verMonto = Gate::allows('beta.licenses.monto.ver');
        $verDescuento = Gate::allows('beta.licenses.descuento.ver');

        // Vista previa del modal de renovación: período actual y nuevo período.
        $renovacion = null;

        if ($this->renovar_id && $lic = ModelsLicencias::find($this->renovar_id)) {
            [$inicio, $fin] = $this->periodoRenovacion($lic);

            $renovacion = [
                'periodicidad' => $lic->periodicidad,
                'actual_inicio' => $lic->fecha_inicio,
                'actual_fin' => $lic->fecha_vencimiento,
                'inicio' => $inicio,
                'fin' => $fin,
            ];
        }

        // ¿La licencia que se está armando exige usuarios (Vigente / Por vencer)?
        $estadoRelevante = $this->licencia_id
            ? ModelsLicencias::find($this->licencia_id)?->estado
            : $this->estado_inicial;

        return view('livewire.licencias.licencias', [
            'exigeUsuarios' => in_array($estadoRelevante, ['V', 'X'], true),
            'opcionesEmpresas' => $this->opcionesEmpresas(),
            'planes' => Plan::primarios()->orderBy('monto')->get(),
            'tipos' => $tipos,
            'calculo' => $this->calcular($tipos),
            'renovacion' => $renovacion,

            // Qué puede ver / hacer este usuario dentro del formulario
            'verPrecios' => $verPrecios,
            'verMonto' => $verMonto,
            'verDescuento' => $verDescuento,
            'aplicarDescuento' => $this->puedeAplicarDescuento(),
            'implementacionBloqueada' => $this->implementacionBloqueada(),
            'verObservaciones' => Gate::allows('beta.licenses.observaciones.ver'),
            'verResumen' => $verPrecios || $verMonto || $verDescuento,
        ]);
    }
}

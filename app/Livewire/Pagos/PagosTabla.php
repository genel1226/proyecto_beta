<?php

namespace App\Livewire\Pagos;

use App\Models\Licencias\LicenciaPago;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\On;
use PowerComponents\LivewirePowerGrid\Button;
use PowerComponents\LivewirePowerGrid\Column;
use PowerComponents\LivewirePowerGrid\Facades\Filter;
use PowerComponents\LivewirePowerGrid\Facades\PowerGrid;
use PowerComponents\LivewirePowerGrid\PowerGridComponent;
use PowerComponents\LivewirePowerGrid\PowerGridFields;

/**
 * Pantalla general de pagos: TODOS los pagos de TODAS las licencias.
 * Es la misma tabla que ve el historial dentro de una licencia (Licencias.php
 * ->verPagos()), solo que aquí sin filtrar por licencia_id, para responder
 * reportes tipo "cuánto facturamos este mes/por esta empresa".
 */
final class PagosTabla extends PowerGridComponent
{
    public string $tableName = 'pagosTablaTable';

    public function setUp(): array
    {
        return [
            PowerGrid::header()
                ->showSearchInput(),
            PowerGrid::footer()
                ->showPerPage()
                ->showRecordCount(),
        ];
    }

    /** Escucha el aviso del componente Pagos al registrar, corregir o anular. */
    #[On('pago-guardado')]
    public function refrescar(): void
    {
        //
    }

    public function datasource(): Builder
    {
        Gate::authorize('beta.pagos.index');

        // with(): evita N+1 (licencia -> empresa, licencia -> plan, quien registró).
        // es_ultimo: si es el pago más reciente de su licencia (solo ese se puede anular).
        return LicenciaPago::query()
            ->select('licencia_pagos.*')
            ->selectRaw('licencia_pagos.id = (SELECT MAX(lp2.id) FROM licencia_pagos lp2 WHERE lp2.licencia_id = licencia_pagos.licencia_id) AS es_ultimo')
            ->with(['licencia.empresa', 'licencia.plan', 'registradoPor']);
    }

    public function relationSearch(): array
    {
        return [];
    }

    public function fields(): PowerGridFields
    {
        return PowerGrid::fields()
            ->add('id')
            ->add('fecha_pago')
            ->add('fecha_pago_formatted', fn (LicenciaPago $p) => $p->fecha_pago->format('d/m/Y H:i'))

            ->add('empresa_nombre', fn (LicenciaPago $p) => e($p->licencia?->empresa?->nombre_comercial ?? '—'))
            ->add('codigo_licencia', fn (LicenciaPago $p) => e($p->licencia?->codigo_licencia ?? '—'))
            ->add('plan_nombre', fn (LicenciaPago $p) => e($p->licencia?->plan?->nombre ?? '—'))

            ->add('monto')
            ->add('implementacion_formatted', fn (LicenciaPago $p) => (float) $p->implementacion > 0 ? number_format((float) $p->implementacion, 2) : '—')

            // Sin fecha_vencimiento_anterior = fue el pago de la venta
            // inicial (o activación); con ella, fue una renovación.
            ->add('tipo_badge', function (LicenciaPago $p) {
                $esRenovacion = $p->fecha_vencimiento_anterior !== null;

                return Blade::render(
                    '<flux:badge color="{{ $color }}" size="sm">{{ $label }}</flux:badge>',
                    $esRenovacion
                        ? ['color' => 'violet', 'label' => 'Renovación']
                        : ['color' => 'green', 'label' => 'Venta / activación']
                );
            })

            ->add('registrado_por_nombre', fn (LicenciaPago $p) => e($p->registradoPor?->name ?? '—'))
            ->add('fecha_vencimiento_nueva_formatted', fn (LicenciaPago $p) => optional($p->fecha_vencimiento_nueva)->format('d/m/Y') ?? '—');
    }

    public function columns(): array
    {
        return [
            Column::make('Fecha de pago', 'fecha_pago_formatted', 'fecha_pago')
                ->sortable(),

            Column::make('Empresa', 'empresa_nombre')
                ->sortable()
                ->searchable(),

            Column::make('Licencia', 'codigo_licencia')
                ->sortable()
                ->searchable(),

            Column::make('Plan', 'plan_nombre')
                ->sortable()
                ->searchable(),

            Column::make('Tipo', 'tipo_badge'),

            // El monto es un dato delicado: solo lo ve quien tiene el permiso de montos de reportes
            // (un rol con beta.pagos.index pero sin beta.reportes.montos ve los pagos pero no cuánto fueron).
            ...(Gate::allows('beta.reportes.montos')
                ? [
                    Column::make('Monto', 'monto')->sortable(),
                    Column::make('Implementación', 'implementacion_formatted', 'implementacion')->sortable(),
                ]
                : []),

            Column::make('Vence ahora', 'fecha_vencimiento_nueva_formatted', 'fecha_vencimiento_nueva')
                ->sortable(),

            Column::make('Registrado por', 'registrado_por_nombre')
                ->sortable(),

            ...(Gate::any(['beta.pagos.edit', 'beta.pagos.eliminar'])
                ? [Column::action('Acciones')]
                : []),
        ];
    }

    public function actions(LicenciaPago $row): array
    {
        $botones = [];

        if (Gate::allows('beta.pagos.edit')) {
            $botones[] = Button::add('edit')
                ->slot(Blade::render('<flux:icon.pencil-square class="size-4" />'))
                ->id()
                ->class('btn-accion btn-ambar')
                ->tooltip('Corregir fecha')
                ->dispatch('editar-pago', ['id' => $row->id]);
        }

        // Solo la última renovación de cada licencia (la venta / activación no se anula aquí).
        if (Gate::allows('beta.pagos.eliminar') && $row->fecha_vencimiento_anterior !== null && (bool) $row->es_ultimo) {
            $botones[] = Button::add('eliminar')
                ->slot(Blade::render('<flux:icon.trash class="size-4" />'))
                ->id()
                ->class('btn-accion btn-rojo')
                ->tooltip('Anular renovación')
                ->dispatch('confirmar-eliminar-pago', ['id' => $row->id]);
        }

        return $botones;
    }

    public function filters(): array
    {
        return [
            Filter::datepicker('fecha_pago'),
            Filter::datepicker('fecha_vencimiento_nueva'),
        ];
    }
}
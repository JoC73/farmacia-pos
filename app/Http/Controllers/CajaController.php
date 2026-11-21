<?php

namespace App\Http\Controllers;

use App\Models\Caja;
use App\Models\CorteMensualCaja;
use App\Models\MovimientoCaja;
use App\Models\MovimientoCajaEdicion;
use App\Models\Sucursal;
use App\Services\MonthlyCashCutoffService;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class CajaController extends Controller
{
    private const VENTANA_DUPLICADO_MINUTOS = 10;

    public function index()
    {
        $user = auth()->user();
        $sucursalId = $user->visibleSucursalId();

        $cajas = Caja::with([
            'usuario',
            'sucursal',
        ])
        ->when($sucursalId, fn ($query) => $query->where('sucursal_id', $sucursalId))
        ->latest()
        ->paginate(20);

        $cajas->getCollection()->each(function (Caja $caja) {
            $resumen = $this->resumenCaja($caja);
            $totalSistema = $this->totalSistemaMostrado($caja, (float) $resumen['disponible']);
            $diferencia = $this->diferenciaCaja($caja, $totalSistema);

            $caja->setAttribute('total_sistema_mostrado', $totalSistema);
            $caja->setAttribute('diferencia_mostrada', $diferencia);
        });

        $cajaAbiertaActual = null;

        if ($sucursalId) {
            $cajaAbiertaActual = Caja::with(['usuario', 'sucursal'])
                ->where('sucursal_id', $sucursalId)
                ->where('estado', 'ABIERTA')
                ->latest()
                ->first();
        }

        $transferencias = collect();
        $totalTransferenciasMes = 0;
        $corteMensualPendiente = app(MonthlyCashCutoffService::class)->pendingForSucursal($sucursalId);
        $corteMensualAviso = app(MonthlyCashCutoffService::class)->warningForSucursal($sucursalId);

        if ($user->can('caja.ver_cierres')) {
            $transferenciasQuery = MovimientoCaja::with([
                'caja.sucursal',
                'usuario',
            ])
                ->where('tipo', 'TRANSFERENCIA_JEFE')
                ->when($sucursalId, function ($query) use ($sucursalId) {
                    $query->whereHas('caja', fn ($cajaQuery) => $cajaQuery->where('sucursal_id', $sucursalId));
                });

            $totalTransferenciasMes = (clone $transferenciasQuery)
                ->whereMonth('fecha_movimiento', now()->month)
                ->whereYear('fecha_movimiento', now()->year)
                ->sum('monto');

            $transferencias = (clone $transferenciasQuery)
                ->withoutGlobalScope('vigentes')
                ->with('anulador')
                ->latest('fecha_movimiento')
                ->latest()
                ->limit(15)
                ->get();
        }

        return view('cajas.index', compact(
            'cajas',
            'transferencias',
            'totalTransferenciasMes',
            'cajaAbiertaActual',
            'corteMensualPendiente',
            'corteMensualAviso'
        ));
    }

    public function createApertura()
    {
        $user = auth()->user();
        $sucursalId = $user->visibleSucursalId();

        if (! $user->canViewAllSucursales() && ! $sucursalId) {
            return redirect()
                ->route('cajas.index')
                ->with('error', 'Tu usuario no tiene sucursal asignada. Un administrador debe editar tu usuario antes de abrir caja.');
        }

        if ($sucursalId) {
            $cajaAbierta = Caja::where('sucursal_id', $sucursalId)
                ->where('estado', 'ABIERTA')
                ->latest()
                ->first();

            if ($cajaAbierta) {
                return redirect()
                    ->route('cajas.index')
                    ->with('success', 'Esta sucursal ya tiene una caja abierta. Puedes continuar usando la caja #' . $cajaAbierta->id . '.');
            }
        }

        $sucursales = Sucursal::where('estado', true)
            ->when($sucursalId, fn ($query) => $query->whereKey($sucursalId))
            ->orderBy('nombre')
            ->get();

        $saldosSugeridos = $sucursales
            ->mapWithKeys(function (Sucursal $sucursal) {
                $ultimaCajaCerrada = $this->ultimaCajaCerrada($sucursal->id);

                return [
                    $sucursal->id => [
                        'monto' => $ultimaCajaCerrada ? (float) $ultimaCajaCerrada->monto_cierre : 0,
                        'tiene_historial' => (bool) $ultimaCajaCerrada,
                        'caja_id' => $ultimaCajaCerrada?->id,
                        'fecha_cierre' => $ultimaCajaCerrada?->fecha_cierre
                            ?->timezone(config('app.timezone'))
                            ?->format('d/m/Y H:i'),
                    ],
                ];
            })
            ->all();

        $puedeCorregirApertura = $this->canOverrideOpeningAmount($user);

        return view('cajas.apertura', compact('sucursales', 'saldosSugeridos', 'puedeCorregirApertura'));
    }

    public function storeApertura(Request $request)
{
    $user = auth()->user();
    $sucursalId = $user->canViewAllSucursales()
        ? (int) $request->input('sucursal_id')
        : (int) $user->sucursal_id;

    $request->validate([

        'monto_apertura' => 'nullable|numeric|min:0',
        'sucursal_id' => $user->canViewAllSucursales()
            ? 'required|exists:sucursales,id'
            : 'nullable',

    ]);

    abort_unless($user->canAccessSucursal($sucursalId), 403);

    if (! $sucursalId) {
        return redirect()
            ->back()
            ->withInput()
            ->with('error', 'No se pudo determinar la sucursal para abrir caja. Verifica que el usuario tenga una sucursal asignada.');
    }

    /*
    |--------------------------------------------------------------------------
    | VALIDAR CAJA ABIERTA POR SUCURSAL
    |--------------------------------------------------------------------------
    */

    $cajaAbierta = Caja::where('sucursal_id', $sucursalId)
            ->where('estado', 'ABIERTA')
            ->exists();

    if ($cajaAbierta) {

        return redirect()
            ->route('cajas.index')
            ->with(
                'success',
                'Esta sucursal ya tiene una caja abierta. Puedes continuar usando la caja existente.'
            );
    }

    $ultimaCajaCerrada = $this->ultimaCajaCerrada($sucursalId);
    $montoSugerido = $ultimaCajaCerrada ? (float) $ultimaCajaCerrada->monto_cierre : 0.0;
    $puedeCorregirApertura = $this->canOverrideOpeningAmount($user);

    if ($ultimaCajaCerrada) {
        $montoApertura = $puedeCorregirApertura
            ? (float) $request->input('monto_apertura', $montoSugerido)
            : $montoSugerido;
    } else {
        $montoApertura = (float) $request->input('monto_apertura', 0);
    }

    $aperturaCorregida = $ultimaCajaCerrada
        && $puedeCorregirApertura
        && abs($montoApertura - $montoSugerido) > 0.009;

    DB::transaction(function () use ($sucursalId, $user, $montoApertura, $ultimaCajaCerrada, $montoSugerido, $aperturaCorregida) {

        $caja = Caja::create([

            'sucursal_id' => $sucursalId,

            'user_id' => $user->id,

            'monto_apertura' => $montoApertura,

            'fecha_apertura' => now(),

            'estado' => 'ABIERTA',

        ]);

        MovimientoCaja::create([

            'caja_id' => $caja->id,

            'user_id' => $user->id,

            'tipo' => 'APERTURA',

            'monto' => $montoApertura,

            'referencia' => $ultimaCajaCerrada
                ? 'Saldo trasladado de caja #' . $ultimaCajaCerrada->id
                : null,

            'descripcion' => $aperturaCorregida
                ? 'Apertura corregida manualmente. Saldo sugerido: Q ' . number_format($montoSugerido, 2)
                : 'Apertura de caja',

        ]);
    });

    return redirect()
        ->route('cajas.index')
        ->with('success', 'Caja abierta correctamente con saldo inicial de Q ' . number_format($montoApertura, 2) . '.');
}

    public function createCierre(Caja $caja)
    {
        $this->authorizeCajaOperation($caja);

        if ($caja->estado === 'CERRADA') {

            return redirect()
                ->route('cajas.index')
                ->with('error', 'La caja ya está cerrada.');
        }

        $resumen = $this->resumenCaja($caja);
        $ventas = $resumen['ventas'];
        $egresos = $resumen['egresos'];
        $transferencias = $resumen['transferencias'];
        $salidas = $resumen['salidas'];
        $totalSistema = $resumen['disponible'];

        return view('cajas.cierre', compact(
            'caja',
            'ventas',
            'egresos',
            'transferencias',
            'salidas',
            'totalSistema'
        ));
    }

    public function storeCierre(Request $request, Caja $caja)
{
    $this->authorizeCajaOperation($caja);

    $request->validate([

        'monto_cierre' => 'required|numeric|min:0',

        'observacion' => 'nullable|max:500',

    ]);

    if ($caja->estado === 'CERRADA') {

        return redirect()
            ->route('cajas.index')
            ->with('error', 'La caja ya fue cerrada.');
    }

    DB::transaction(function () use ($request, $caja) {

        $resumen = $this->resumenCaja($caja);
        $totalSistema = $resumen['disponible'];

        $diferencia =
            $request->monto_cierre - $totalSistema;

        $caja->update([

            'monto_cierre' => $request->monto_cierre,

            'total_sistema' => $totalSistema,

            'diferencia' => $diferencia,

            'fecha_cierre' => now(),

            'estado' => 'CERRADA',

            'observacion' => $request->observacion,

        ]);

        MovimientoCaja::create([

            'caja_id' => $caja->id,

            'user_id' => auth()->id(),

            'tipo' => 'CIERRE',

            'monto' => $request->monto_cierre,

            'descripcion' => 'Cierre de caja',

        ]);
    });

    return redirect()
        ->route('cajas.index')
        ->with('success', 'Caja cerrada correctamente.');
}

    public function createEgreso(Caja $caja)
    {
        $this->validarCajaParaEgreso($caja);

        $formToken = (string) Str::uuid();

        return view('cajas.egreso', compact('caja', 'formToken'));
    }

    public function storeEgreso(Request $request, Caja $caja)
    {
        $this->validarCajaParaEgreso($caja);

        $data = $request->validate([
            'referencia' => 'required|string|max:120',
            'fecha_movimiento' => 'required|date',
            'monto' => 'required|numeric|min:0.01',
            'descripcion' => 'nullable|string|max:500',
            'form_token' => 'nullable|string|max:64',
        ]);

        $registrado = DB::transaction(function () use ($caja, $data) {
            $cajaBloqueada = Caja::whereKey($caja->id)->lockForUpdate()->first();

            if (! $cajaBloqueada || $cajaBloqueada->estado !== 'ABIERTA') {
                return null;
            }

            if ($this->movimientoYaRegistrado($cajaBloqueada, $data['form_token'] ?? null)) {
                return false;
            }

            MovimientoCaja::create([
                'caja_id' => $cajaBloqueada->id,
                'user_id' => auth()->id(),
                'tipo' => 'EGRESO',
                'monto' => $data['monto'],
                'fecha_movimiento' => $data['fecha_movimiento'],
                'referencia' => $data['referencia'],
                'descripcion' => $data['descripcion'] ?? null,
                'form_token' => $data['form_token'] ?? null,
            ]);

            return true;
        });

        if ($registrado === null) {
            return redirect()
                ->route('cajas.show', $caja)
                ->with('error', 'La caja ya no esta abierta. No se registro el egreso.');
        }

        return redirect()
            ->route('cajas.show', $caja)
            ->with('success', $registrado
                ? 'Egreso de caja registrado correctamente.'
                : 'Este egreso ya estaba registrado. No se duplico.');
    }

    public function createTransferencia(Caja $caja)
    {
        $this->validarCajaParaTransferencia($caja);

        $resumen = $this->resumenCaja($caja);
        $disponible = $resumen['disponible'];
        $formToken = (string) Str::uuid();

        return view('cajas.transferencia', compact('caja', 'disponible', 'resumen', 'formToken'));
    }

    public function storeTransferencia(Request $request, Caja $caja)
    {
        $this->validarCajaParaTransferencia($caja);

        $data = $request->validate([
            'referencia' => 'required|string|max:120',
            'fecha_movimiento' => 'required|date',
            'monto' => 'required|numeric|min:0.01',
            'descripcion' => 'nullable|string|max:500',
            'form_token' => 'nullable|string|max:64',
            'accion' => 'nullable|in:corregir,otra',
            'reemplaza_id' => 'nullable|integer',
        ]);

        $resultado = DB::transaction(function () use ($caja, $data) {
            $cajaBloqueada = Caja::whereKey($caja->id)->lockForUpdate()->first();

            if (! $cajaBloqueada || $cajaBloqueada->estado !== 'ABIERTA') {
                return ['estado' => 'cerrada'];
            }

            // Mismo formulario enviado mas de una vez: solo cuenta el primero.
            if ($this->movimientoYaRegistrado($cajaBloqueada, $data['form_token'] ?? null)) {
                return ['estado' => 'repetida'];
            }

            $accion = $data['accion'] ?? null;

            // Posible duplicado: hay otra transferencia reciente en esta caja.
            if (! $accion) {
                $reciente = MovimientoCaja::with('usuario')
                    ->where('caja_id', $cajaBloqueada->id)
                    ->where('tipo', 'TRANSFERENCIA_JEFE')
                    ->where('es_corte_mensual', false)
                    ->where('created_at', '>=', now()->subMinutes(self::VENTANA_DUPLICADO_MINUTOS))
                    ->latest('id')
                    ->first();

                if ($reciente) {
                    return ['estado' => 'duplicado', 'reciente' => $reciente];
                }
            }

            $reemplazada = false;

            if ($accion === 'corregir') {
                $anterior = MovimientoCaja::where('caja_id', $cajaBloqueada->id)
                    ->whereKey((int) ($data['reemplaza_id'] ?? 0))
                    ->where('tipo', 'TRANSFERENCIA_JEFE')
                    ->where('es_corte_mensual', false)
                    ->lockForUpdate()
                    ->first();

                if (! $anterior) {
                    return ['estado' => 'sin_anterior'];
                }

                $anterior->update([
                    'anulada_at' => now(),
                    'anulada_por' => auth()->id(),
                    'motivo_anulacion' => 'Reemplazada por correccion (nueva referencia ' . $data['referencia'] . ')',
                ]);

                $reemplazada = true;
            }

            $disponible = $this->efectivoDisponibleParaTransferencia($cajaBloqueada);

            if (round((float) $data['monto'], 2) > round($disponible, 2)) {
                throw ValidationException::withMessages([
                    'monto' => 'La transferencia no puede superar el efectivo disponible para enviar al jefe.',
                ]);
            }

            MovimientoCaja::create([
                'caja_id' => $cajaBloqueada->id,
                'user_id' => auth()->id(),
                'tipo' => 'TRANSFERENCIA_JEFE',
                'monto' => $data['monto'],
                'fecha_movimiento' => $data['fecha_movimiento'],
                'referencia' => $data['referencia'],
                'descripcion' => ($data['descripcion'] ?? null) ?: 'Transferencia a jefe',
                'form_token' => $data['form_token'] ?? null,
            ]);

            return ['estado' => 'ok', 'reemplazada' => $reemplazada];
        });

        switch ($resultado['estado']) {
            case 'cerrada':
                return redirect()
                    ->route('cajas.index')
                    ->with('error', 'La caja ya no esta abierta. No se registro la transferencia.');

            case 'repetida':
                return redirect()
                    ->route('cajas.index')
                    ->with('success', 'Esta transferencia ya estaba registrada. No se duplico.');

            case 'duplicado':
                $reciente = $resultado['reciente'];

                return back()
                    ->withInput()
                    ->with('duplicado', [
                        'id' => $reciente->id,
                        'monto' => (float) $reciente->monto,
                        'referencia' => $reciente->referencia,
                        'usuario' => $reciente->usuario->name ?? '-',
                        'hace' => max(1, (int) $reciente->created_at->diffInMinutes(now())),
                    ]);

            case 'sin_anterior':
                return back()
                    ->withInput()
                    ->withErrors(['monto' => 'La transferencia a corregir ya no esta disponible. Revisa el historial e intenta de nuevo.']);
        }

        return redirect()
            ->route('cajas.index')
            ->with('success', $resultado['reemplazada']
                ? 'Transferencia corregida. La anterior quedo anulada y solo cuenta la nueva.'
                : 'Transferencia a jefe registrada correctamente. El disponible de la sucursal fue actualizado.');
    }

    public function editTransferencia(Caja $caja, MovimientoCaja $movimiento)
    {
        $this->validarTransferenciaEditable($caja, $movimiento);

        $resumen = $this->resumenCaja($caja);
        $maximo = round($resumen['disponible'] + (float) $movimiento->monto, 2);
        $movimiento->load(['ediciones.usuario', 'usuario']);

        return view('cajas.transferencia-editar', compact('caja', 'movimiento', 'resumen', 'maximo'));
    }

    public function updateTransferencia(Request $request, Caja $caja, MovimientoCaja $movimiento)
    {
        $this->validarTransferenciaEditable($caja, $movimiento);

        $data = $request->validate([
            'referencia' => 'required|string|max:120',
            'fecha_movimiento' => 'required|date',
            'monto' => 'required|numeric|min:0.01',
            'descripcion' => 'nullable|string|max:500',
        ]);

        $error = null;

        DB::transaction(function () use ($caja, $movimiento, $data, &$error) {
            $cajaBloqueada = Caja::whereKey($caja->id)->lockForUpdate()->first();
            $movimientoActual = MovimientoCaja::whereKey($movimiento->id)->lockForUpdate()->first();

            if (! $cajaBloqueada || $cajaBloqueada->estado !== 'ABIERTA') {
                $error = 'Solo se pueden editar transferencias de una caja abierta.';
                return;
            }

            if (! $movimientoActual || ! $movimientoActual->esTransferenciaEditable() || (int) $movimientoActual->caja_id !== (int) $cajaBloqueada->id) {
                $error = 'Esta transferencia no se puede editar.';
                return;
            }

            $disponibleSinEsta = $this->resumenCaja($cajaBloqueada)['disponible'] + (float) $movimientoActual->monto;
            $montoNuevo = round((float) $data['monto'], 2);

            if ($montoNuevo > round($disponibleSinEsta, 2)) {
                $error = 'La transferencia no puede superar el efectivo disponible para enviar al jefe.';
                return;
            }

            $descripcionNueva = ($data['descripcion'] ?? null) ?: 'Transferencia a jefe';
            $fechaNueva = \Illuminate\Support\Carbon::parse($data['fecha_movimiento']);
            $fechaAnterior = $movimientoActual->fecha_movimiento;

            $cambio = round((float) $movimientoActual->monto, 2) !== $montoNuevo
                || (string) $movimientoActual->referencia !== (string) $data['referencia']
                || (string) $movimientoActual->descripcion !== (string) $descripcionNueva
                || ! $fechaAnterior
                || $fechaAnterior->format('Y-m-d H:i') !== $fechaNueva->format('Y-m-d H:i');

            if (! $cambio) {
                return;
            }

            MovimientoCajaEdicion::create([
                'movimiento_caja_id' => $movimientoActual->id,
                'user_id' => auth()->id(),
                'monto_anterior' => $movimientoActual->monto,
                'monto_nuevo' => $montoNuevo,
                'referencia_anterior' => $movimientoActual->referencia,
                'referencia_nueva' => $data['referencia'],
                'fecha_movimiento_anterior' => $fechaAnterior,
                'fecha_movimiento_nueva' => $fechaNueva,
                'descripcion_anterior' => $movimientoActual->descripcion,
                'descripcion_nueva' => $descripcionNueva,
            ]);

            $movimientoActual->update([
                'monto' => $montoNuevo,
                'referencia' => $data['referencia'],
                'fecha_movimiento' => $fechaNueva,
                'descripcion' => $descripcionNueva,
            ]);
        });

        if ($error) {
            return back()
                ->withInput()
                ->withErrors(['monto' => $error]);
        }

        return redirect()
            ->route('cajas.show', $caja)
            ->with('success', 'Transferencia actualizada correctamente. El cambio quedo en el historial.');
    }

    public function anularTransferencia(Request $request, Caja $caja, MovimientoCaja $movimiento)
    {
        $this->validarTransferenciaEditable($caja, $movimiento);

        $data = $request->validate([
            'motivo_anulacion' => 'required|string|min:5|max:500',
        ]);

        $error = null;

        DB::transaction(function () use ($caja, $movimiento, $data, &$error) {
            $cajaBloqueada = Caja::whereKey($caja->id)->lockForUpdate()->first();
            $movimientoActual = MovimientoCaja::whereKey($movimiento->id)->lockForUpdate()->first();

            if (! $cajaBloqueada || $cajaBloqueada->estado !== 'ABIERTA') {
                $error = 'Solo se pueden anular transferencias de una caja abierta.';
                return;
            }

            if (! $movimientoActual || ! $movimientoActual->esTransferenciaEditable() || (int) $movimientoActual->caja_id !== (int) $cajaBloqueada->id) {
                $error = 'Esta transferencia no se puede anular.';
                return;
            }

            $movimientoActual->update([
                'anulada_at' => now(),
                'anulada_por' => auth()->id(),
                'motivo_anulacion' => $data['motivo_anulacion'],
            ]);
        });

        if ($error) {
            return redirect()
                ->route('cajas.show', $caja)
                ->with('error', $error);
        }

        return redirect()
            ->route('cajas.show', $caja)
            ->with('success', 'Transferencia anulada. El efectivo volvio al disponible de la caja.');
    }

    public function createCorteMensual()
    {
        $user = auth()->user();
        $sucursalId = $user->visibleSucursalId();

        if (! $sucursalId) {
            return redirect()
                ->route('cajas.index')
                ->with('error', 'Selecciona una sucursal para registrar el corte mensual.');
        }

        $service = app(MonthlyCashCutoffService::class);
        $periodo = $service->pendingForSucursal($sucursalId)
            ?? $service->warningForSucursal($sucursalId);

        if (! $periodo) {
            return redirect()
                ->route('cajas.index')
                ->with('success', 'No hay corte mensual pendiente para esta sucursal.');
        }

        $caja = Caja::with(['usuario', 'sucursal'])
            ->where('sucursal_id', $sucursalId)
            ->where('estado', 'ABIERTA')
            ->latest()
            ->first();

        if (! $caja) {
            return redirect()
                ->route('cajas.index')
                ->with('error', 'Debes abrir caja antes de registrar el corte mensual. La apertura tomara el saldo del ultimo cierre.');
        }

        if ($service->cutoffExists($sucursalId, $periodo['year'], $periodo['month'])) {
            return redirect()
                ->route('cajas.index')
                ->with('success', 'El corte mensual de ' . $periodo['label'] . ' ya fue registrado.');
        }

        $resumen = $service->resumenCaja($caja);

        return view('cajas.corte-mensual', compact('caja', 'periodo', 'resumen'));
    }

    public function storeCorteMensual(Request $request)
    {
        $user = auth()->user();
        $sucursalId = $user->visibleSucursalId();

        abort_unless($sucursalId && $user->canAccessSucursal($sucursalId), 403);

        $data = $request->validate([
            'periodo_year' => 'required|integer|min:2026|max:2100',
            'periodo_month' => 'required|integer|min:1|max:12',
            'monto_transferido' => 'required|numeric|min:0',
            'referencia' => 'nullable|string|max:120',
            'observacion' => 'nullable|string|max:500',
        ]);

        $service = app(MonthlyCashCutoffService::class);
        $periodo = $service->pendingForSucursal($sucursalId)
            ?? $service->warningForSucursal($sucursalId);

        if (
            ! $periodo
            || (int) $data['periodo_year'] !== (int) $periodo['year']
            || (int) $data['periodo_month'] !== (int) $periodo['month']
        ) {
            return redirect()
                ->route('cajas.index')
                ->with('error', 'No hay un corte mensual pendiente para el periodo solicitado.');
        }

        if ($service->cutoffExists($sucursalId, (int) $data['periodo_year'], (int) $data['periodo_month'])) {
            return redirect()
                ->route('cajas.index')
                ->with('success', 'Este corte mensual ya fue registrado anteriormente.');
        }

        $caja = Caja::where('sucursal_id', $sucursalId)
            ->where('estado', 'ABIERTA')
            ->latest()
            ->first();

        if (! $caja) {
            return redirect()
                ->route('cajas.index')
                ->with('error', 'Debes tener caja abierta para registrar el corte mensual.');
        }

        DB::transaction(function () use ($service, $user, $sucursalId, $data) {
            if ($service->cutoffExists($sucursalId, (int) $data['periodo_year'], (int) $data['periodo_month'])) {
                throw \Illuminate\Validation\ValidationException::withMessages([
                    'periodo_month' => 'Este corte mensual ya fue registrado anteriormente.',
                ]);
            }

            $caja = Caja::where('sucursal_id', $sucursalId)
                ->where('estado', 'ABIERTA')
                ->lockForUpdate()
                ->latest()
                ->first();

            if (! $caja) {
                throw \Illuminate\Validation\ValidationException::withMessages([
                    'caja' => 'Debes tener caja abierta para registrar el corte mensual.',
                ]);
            }

            $resumen = $service->resumenCaja($caja);
            $montoTransferido = round((float) $data['monto_transferido'], 2);
            $disponible = round((float) $resumen['disponible_antes'], 2);

            if ($montoTransferido > $disponible) {
                throw \Illuminate\Validation\ValidationException::withMessages([
                    'monto_transferido' => 'El monto transferido no puede superar el disponible de caja.',
                ]);
            }

            if ($montoTransferido > 0) {
                MovimientoCaja::create([
                    'caja_id' => $caja->id,
                    'user_id' => $user->id,
                    'tipo' => 'TRANSFERENCIA_JEFE',
                    'monto' => $montoTransferido,
                    'fecha_movimiento' => now(),
                    'es_corte_mensual' => true,
                    'referencia' => $data['referencia'] ?? 'CORTE-MENSUAL-' . $data['periodo_year'] . '-' . str_pad((string) $data['periodo_month'], 2, '0', STR_PAD_LEFT),
                    'descripcion' => ($data['observacion'] ?? null) ?: 'Corte mensual de caja',
                ]);
            }

            CorteMensualCaja::create([
                'sucursal_id' => $sucursalId,
                'caja_id' => $caja->id,
                'user_id' => $user->id,
                'periodo_year' => (int) $data['periodo_year'],
                'periodo_month' => (int) $data['periodo_month'],
                'saldo_inicial' => $resumen['saldo_inicial'],
                'ventas' => $resumen['ventas'],
                'egresos' => $resumen['egresos'],
                'transferencias_previas' => $resumen['transferencias_previas'],
                'disponible_antes' => $disponible,
                'monto_transferido' => $montoTransferido,
                'saldo_restante' => round($disponible - $montoTransferido, 2),
                'fecha_corte' => now(),
                'referencia' => $data['referencia'] ?? null,
                'observacion' => $data['observacion'] ?? null,
            ]);
        });

        return redirect()
            ->route('cajas.index')
            ->with('success', 'Corte mensual registrado correctamente.');
    }

    public function show(Caja $caja)
    {
        $this->authorizeCajaVisibility($caja);

        $caja->load([
            'usuario',
            'sucursal',
            'movimientos' => fn ($query) => $query->withoutGlobalScope('vigentes')->latest('fecha_movimiento')->latest(),
            'movimientos.usuario',
            'movimientos.ediciones',
        ]);

        $resumen = $this->resumenCaja($caja);
        $ventas = $resumen['ventas'];
        $egresos = $resumen['egresos'];
        $transferencias = $resumen['transferencias'];
        $totalSistema = $this->totalSistemaMostrado($caja, (float) $resumen['disponible']);
        $diferencia = $this->diferenciaCaja($caja, $totalSistema);

        return view('cajas.show', compact(
            'caja',
            'ventas',
            'egresos',
            'transferencias',
            'totalSistema',
            'diferencia'
        ));
    }

    private function egresosRegistrados(Caja $caja): float
    {
        return (float) MovimientoCaja::where('caja_id', $caja->id)
            ->where('tipo', 'EGRESO')
            ->sum('monto');
    }

    private function transferenciasRegistradas(Caja $caja): float
    {
        return (float) MovimientoCaja::where('caja_id', $caja->id)
            ->where('tipo', 'TRANSFERENCIA_JEFE')
            ->sum('monto');
    }

    private function salidasRegistradas(Caja $caja): float
    {
        return (float) MovimientoCaja::where('caja_id', $caja->id)
            ->whereIn('tipo', ['EGRESO', 'TRANSFERENCIA_JEFE'])
            ->sum('monto');
    }

    private function ventasRegistradas(Caja $caja): float
    {
        return (float) MovimientoCaja::where('caja_id', $caja->id)
            ->where('tipo', 'VENTA')
            ->sum('monto');
    }

    private function validarCajaParaEgreso(Caja $caja): void
    {
        $this->authorizeCajaOperation($caja);

        if ($caja->estado === 'CERRADA') {
            abort(403, 'No se pueden registrar egresos en una caja cerrada.');
        }
    }

    private function validarCajaParaTransferencia(Caja $caja): void
    {
        $this->authorizeSucursalAccess($caja);

        if ($caja->estado === 'CERRADA') {
            abort(403, 'No se pueden registrar transferencias en una caja cerrada.');
        }

        $user = auth()->user();

        abort_unless(
            $user->can('caja.abrir')
                || $user->can('ventas.crear')
                || $user->can('caja.ver_cierres')
                || $user->hasAnyRole(['Administrador', 'Administrador Global', 'Super Usuario']),
            403,
            'Tu usuario no tiene permiso para registrar transferencias.'
        );
    }

    private function movimientoYaRegistrado(Caja $caja, ?string $formToken): bool
    {
        if (! $formToken) {
            return false;
        }

        return MovimientoCaja::withoutGlobalScope('vigentes')
            ->where('caja_id', $caja->id)
            ->where('form_token', $formToken)
            ->exists();
    }

    private function validarTransferenciaEditable(Caja $caja, MovimientoCaja $movimiento): void
    {
        $this->validarCajaParaTransferencia($caja);

        abort_unless((int) $movimiento->caja_id === (int) $caja->id, 404);
        abort_unless($movimiento->esTransferenciaEditable(), 403, 'Esta transferencia no se puede editar.');
    }

    private function efectivoDisponibleParaTransferencia(Caja $caja): float
    {
        return $this->resumenCaja($caja)['disponible'];
    }

    private function resumenCaja(Caja $caja): array
    {
        $apertura = (float) $caja->monto_apertura;
        $ventas = $this->ventasRegistradas($caja);
        $egresos = $this->egresosRegistrados($caja);
        $transferencias = $this->transferenciasRegistradas($caja);
        $salidas = $egresos + $transferencias;

        return [
            'apertura' => $apertura,
            'ventas' => $ventas,
            'egresos' => $egresos,
            'transferencias' => $transferencias,
            'salidas' => $salidas,
            'disponible' => $apertura + $ventas - $salidas,
        ];
    }

    private function diferenciaCaja(Caja $caja, float $totalSistema): float
    {
        if ($caja->estado !== 'CERRADA' || $caja->monto_cierre === null) {
            return 0;
        }

        return (float) $caja->monto_cierre - $totalSistema;
    }

    private function totalSistemaMostrado(Caja $caja, float $disponibleActual): float
    {
        if ($caja->estado === 'CERRADA') {
            return (float) $caja->total_sistema;
        }

        return $disponibleActual;
    }

    private function ultimaCajaCerrada(int $sucursalId): ?Caja
    {
        return Caja::where('sucursal_id', $sucursalId)
            ->where('estado', 'CERRADA')
            ->whereNotNull('monto_cierre')
            ->latest('fecha_cierre')
            ->latest('id')
            ->first();
    }

    private function canOverrideOpeningAmount($user): bool
    {
        return $user->hasAnyRole(['Administrador', 'Administrador Global', 'Super Usuario']);
    }

    private function authorizeSucursalAccess(Caja $caja): void
    {
        abort_unless(auth()->user()->canAccessSucursal($caja->sucursal_id), 403, 'No tienes acceso a la sucursal de esta caja.');
    }

    private function authorizeCajaOperation(Caja $caja): void
    {
        $this->authorizeSucursalAccess($caja);

        abort_unless($caja->estado === 'ABIERTA' || auth()->user()->can('caja.ver_cierres'), 403);
    }

    private function authorizeCajaVisibility(Caja $caja): void
    {
        $this->authorizeSucursalAccess($caja);
    }
}

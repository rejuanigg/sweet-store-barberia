<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\StoreAppointmentRequest;
use App\Http\Resources\AppointmentResource;
use App\Models\Appointment;
use App\Models\Shop;
use App\Models\User;
use App\Services\AppointmentService;
use Carbon\Carbon;
use Illuminate\Http\Request;

class AppointmentController extends Controller
{
    public function __construct(private AppointmentService $service)
    {
    }

    /**
     * Cliente: sus turnos. Barbero: los suyos. Gerente: los de su sucursal. Owner: los de todas las sucursales de su barbería.
     * Filtros: ?scope=active|history, ?date=YYYY-MM-DD, ?status=, ?shop_id= (sucursal)
     */
    public function index(Request $request)
    {
        $data = $request->validate([
            'scope' => 'nullable|in:active,history',
            'date' => 'nullable|date',
            'status' => 'nullable|in:pending,confirmed,in_progress,completed,cancelled,no_show',
            'shop_id' => 'nullable|integer|exists:shops,id',
        ]);

        $user = $request->user();
        $query = Appointment::query()->with(['barber:id,name', 'client:id,name', 'shop:id,name,address']);

        match (true) {
            $user->role === 'client' => $query->where('client_id', $user->id),
            $user->role === 'owner' && $user->business_id => $query->whereIn(
                'shop_id',
                Shop::where('business_id', $user->business_id)->select('id')
            ),
            $user->role === 'manager' && $user->shop_id => $query->where('shop_id', $user->shop_id),
            $user->role === 'employed' && $user->shop_id => $query->where('barber_id', $user->id),
            default => abort(403, 'No Autorizado'),
        };

        $query
            ->when(($data['scope'] ?? null) === 'active', fn ($q) => $q->whereIn('status', Appointment::ACTIVE))
            ->when(($data['scope'] ?? null) === 'history', fn ($q) => $q->whereIn('status', Appointment::CLOSED))
            ->when($data['status'] ?? null, fn ($q, $s) => $q->where('status', $s))
            ->when($data['shop_id'] ?? null, fn ($q, $id) => $q->where('shop_id', $id))
            ->when($data['date'] ?? null, fn ($q, $d) => $q->whereDate('starts_at', Carbon::parse($d)->toDateString()));

        return AppointmentResource::collection($query->orderBy('starts_at')->paginate(20));
    }

    public function store(StoreAppointmentRequest $request)
    {
        $data = $request->validated();

        $barber = User::where('role', 'employed')->whereNotNull('shop_id')->find($data['barber_id']);
        abort_unless($barber, 422, 'El barbero seleccionado no existe.');

        $startsAt = Carbon::parse($data['starts_at'], config('app.timezone'))->setTimezone(config('app.timezone'));

        $appointment = $this->service->create($request->user(), $barber, $startsAt, $data['notes'] ?? null);

        return (new AppointmentResource($appointment->load(['barber:id,name', 'client:id,name', 'shop:id,name,address'])))
            ->response()->setStatusCode(201);
    }

    public function show(Request $request, Appointment $appointment)
    {
        $this->authorizeView($request->user(), $appointment);

        return new AppointmentResource($appointment->load(['barber:id,name', 'client:id,name', 'shop:id,name,address']));
    }

    /** Barbero/owner: confirmar (con duración opcional), iniciar, completar, no_show o cancelar. */
    public function updateStatus(Request $request, Appointment $appointment)
    {
        $this->authorizeManage($request->user(), $appointment);

        $data = $request->validate([
            'status' => 'required|in:confirmed,in_progress,completed,cancelled,no_show',
            'duration_minutes' => 'nullable|integer|min:'.Appointment::MIN_DURATION.'|max:'.Appointment::MAX_DURATION.'|multiple_of:'.Appointment::STEP,
        ]);

        $updated = $this->service->changeStatus($appointment, $data['status'], $data['duration_minutes'] ?? null);

        return new AppointmentResource($updated->load(['barber:id,name', 'client:id,name', 'shop:id,name,address']));
    }

    /**
     * Barbero/owner: define la duración estimada (duration_minutes) o la
     * extiende de a 10 minutos (extend_minutes).
     */
    public function updateDuration(Request $request, Appointment $appointment)
    {
        $this->authorizeManage($request->user(), $appointment);

        $step = Appointment::STEP;
        $data = $request->validate([
            'duration_minutes' => "required_without:extend_minutes|prohibits:extend_minutes|integer|min:".Appointment::MIN_DURATION."|multiple_of:$step",
            'extend_minutes' => "required_without:duration_minutes|prohibits:duration_minutes|integer|min:$step|multiple_of:$step",
        ]);

        $updated = $this->service->adjustDuration(
            $appointment,
            $data['duration_minutes'] ?? null,
            $data['extend_minutes'] ?? null
        );

        return new AppointmentResource($updated->load(['barber:id,name', 'client:id,name', 'shop:id,name,address']));
    }

    /** El cliente cancela su propio turno. */
    public function cancel(Request $request, Appointment $appointment)
    {
        abort_unless($appointment->client_id === $request->user()->id, 403, 'No Autorizado');

        $updated = $this->service->cancelByClient($appointment);

        return new AppointmentResource($updated->load(['barber:id,name', 'client:id,name', 'shop:id,name,address']));
    }

    private function authorizeView(User $user, Appointment $appointment): void
    {
        abort_unless(
            $appointment->client_id === $user->id || $this->manages($user, $appointment),
            403,
            'No Autorizado'
        );
    }

    private function authorizeManage(User $user, Appointment $appointment): void
    {
        abort_unless($this->manages($user, $appointment), 403, 'No Autorizado');
    }

    private function manages(User $user, Appointment $appointment): bool
    {
        if (in_array($user->role, ['owner', 'manager'], true)) {
            return $user->managesShop($appointment->shop);
        }

        return $user->role === 'employed'
            && $user->shop_id === $appointment->shop_id
            && $appointment->barber_id === $user->id;
    }
}

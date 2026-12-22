<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Resources\BarberResource;
use App\Http\Resources\ShopResource;
use App\Http\Resources\UserResource;
use App\Models\Appointment;
use App\Models\Shop;
use App\Models\User;
use App\Services\AvailabilityService;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

/**
 * Sucursales. Cada sucursal pertenece a una barbería (Business).
 * El owner administra todas las de su barbería; el gerente, solo la suya.
 */
class ShopController extends Controller
{
    public function __construct(private AvailabilityService $availability)
    {
    }

    /** GET /shops?business_id= */
    public function index(Request $request)
    {
        $data = $request->validate(['business_id' => 'nullable|integer|exists:businesses,id']);

        $shops = Shop::with('business')
            ->when($data['business_id'] ?? null, fn ($q, $id) => $q->where('business_id', $id))
            ->orderBy('name')
            ->paginate(15);

        return ShopResource::collection($shops);
    }

    public function show(Shop $shop)
    {
        return new ShopResource($shop->load('business'));
    }

    /** El owner abre una sucursal nueva en su barbería. */
    public function store(Request $request)
    {
        $owner = $request->user();
        abort_unless($owner->business_id, 422, 'Primero debes crear tu barbería.');

        $data = $request->validate([
            'name' => 'required|string|max:100',
            'address' => 'nullable|string|max:255',
            'phone' => 'nullable|string|max:30',
        ]);

        $slug = Str::slug($data['name']);
        if (Shop::where('slug', $slug)->exists()) {
            $slug .= '-'.Str::lower(Str::random(5));
        }

        $shop = Shop::create($data + ['slug' => $slug, 'business_id' => $owner->business_id]);

        return (new ShopResource($shop->load('business')))->response()->setStatusCode(201);
    }

    public function update(Request $request, Shop $shop)
    {
        $this->authorizeManage($request->user(), $shop);

        $shop->update($request->validate([
            'name' => 'sometimes|required|string|max:100',
            'address' => 'sometimes|nullable|string|max:255',
            'phone' => 'sometimes|nullable|string|max:30',
        ]));

        return new ShopResource($shop->load('business'));
    }

    /** Solo se puede cerrar una sucursal sin barberos ni historial de turnos. */
    public function destroy(Request $request, Shop $shop)
    {
        $this->authorizeOwner($request->user(), $shop);

        abort_if($shop->users()->exists(), 422, 'Reasigna a los barberos de la sucursal antes de eliminarla.');
        abort_if($shop->appointments()->exists(), 422, 'La sucursal tiene turnos registrados y no se puede eliminar.');

        $shop->delete();

        return response()->noContent();
    }

    public function barbers(Shop $shop)
    {
        return BarberResource::collection(
            $shop->barbers()->with('schedules')->orderBy('name')->get()
        );
    }

    /** Barberos libres en un horario: GET /shops/{shop}/barbers/available?at=...&duration=30 */
    public function availableBarbers(Request $request, Shop $shop)
    {
        $data = $request->validate([
            'at' => 'required|date|after:now',
            'duration' => 'nullable|integer|min:'.Appointment::MIN_DURATION.'|max:'.Appointment::MAX_DURATION,
        ]);

        $at = Carbon::parse($data['at'], config('app.timezone'))->setTimezone(config('app.timezone'));

        return BarberResource::collection(
            $this->availability->availableBarbers($shop, $at, (int) ($data['duration'] ?? Appointment::DEFAULT_DURATION))
        );
    }

    /**
     * El owner asigna un usuario existente (por email) como barbero de esta sucursal.
     * Si ya era barbero de otra sucursal de la misma barbería, lo traslada.
     */
    public function addBarber(Request $request, Shop $shop)
    {
        $this->authorizeManage($request->user(), $shop);

        $data = $request->validate(['email' => 'required|email|exists:users,email']);
        $user = User::where('email', $data['email'])->firstOrFail();

        abort_if(in_array($user->role, ['owner', 'manager'], true), 422, 'Un owner o gerente no puede ser asignado como barbero.');

        if ($user->shop_id && $user->shop_id !== $shop->id) {
            $sameBusiness = Shop::whereKey($user->shop_id)->where('business_id', $shop->business_id)->exists();
            abort_unless($sameBusiness, 422, 'El usuario ya pertenece a otra barbería.');
            abort_if(
                $user->barberAppointments()->whereIn('status', Appointment::ACTIVE)->exists(),
                422,
                'El barbero tiene turnos activos en su sucursal actual.'
            );
        }

        $user->role = 'employed';
        $user->shop_id = $shop->id;
        $user->save();

        return new BarberResource($user);
    }

    public function removeBarber(Request $request, Shop $shop, User $user)
    {
        $this->authorizeManage($request->user(), $shop);
        abort_unless($user->shop_id === $shop->id && $user->role === 'employed', 404);

        abort_if(
            $user->barberAppointments()->whereIn('status', Appointment::ACTIVE)->exists(),
            422,
            'El barbero tiene turnos activos.'
        );

        $user->shop_id = null;
        $user->role = 'client';
        $user->save();

        return response()->noContent();
    }

    /** Gerente + barberos de la sucursal, para la pantalla de personal. */
    public function staff(Request $request, Shop $shop)
    {
        $this->authorizeManage($request->user(), $shop);

        return UserResource::collection(
            $shop->users()->whereIn('role', ['manager', 'employed'])->orderBy('role')->orderBy('name')->get()
        );
    }

    /** Solo el owner designa al gerente. Cada sucursal tiene uno. */
    public function assignManager(Request $request, Shop $shop)
    {
        $this->authorizeOwner($request->user(), $shop);

        $data = $request->validate(['email' => 'required|email|exists:users,email']);
        $user = User::where('email', $data['email'])->firstOrFail();

        abort_if($user->role === 'owner', 422, 'Un owner no puede ser gerente.');

        $current = $shop->users()->where('role', 'manager')->first();
        abort_if($current && $current->id !== $user->id, 422, 'La sucursal ya tiene un gerente. Quítalo antes de designar otro.');

        if ($user->shop_id && $user->shop_id !== $shop->id) {
            $sameBusiness = Shop::whereKey($user->shop_id)->where('business_id', $shop->business_id)->exists();
            abort_unless($sameBusiness, 422, 'El usuario ya pertenece a otra barbería.');
        }
        abort_if(
            $user->role === 'employed' && $user->barberAppointments()->whereIn('status', Appointment::ACTIVE)->exists(),
            422,
            'El usuario tiene turnos activos como barbero.'
        );

        $user->role = 'manager';
        $user->shop_id = $shop->id;
        $user->save();

        return new UserResource($user);
    }

    public function removeManager(Request $request, Shop $shop)
    {
        $this->authorizeOwner($request->user(), $shop);

        $manager = $shop->users()->where('role', 'manager')->first();
        abort_unless($manager, 404, 'La sucursal no tiene gerente.');

        $manager->role = 'client';
        $manager->shop_id = null;
        $manager->save();

        return response()->noContent();
    }

    private function authorizeManage(User $user, Shop $shop): void
    {
        abort_unless($user->managesShop($shop), 403, 'No Autorizado');
    }

    private function authorizeOwner(User $user, Shop $shop): void
    {
        abort_unless($user->role === 'owner' && $user->managesShop($shop), 403, 'No Autorizado');
    }
}

<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Services\UserAccountSafetyService;
use Illuminate\Http\Request;

class ClientController extends Controller
{
    public function index(Request $request, UserAccountSafetyService $safety)
    {
        $validated = $request->validate([
            'account_filter' => ['nullable', 'in:suspicious,unverified,verified,without_orders'],
        ]);
        $perPage = (int) $request->get('per_page', 20);
        $perPage = in_array($perPage, [20, 30, 40, 100], true) ? $perPage : 20;
        $query = User::whereIn('user_type', User::USER_TYPES)->withCount('orders');

        if ($request->filled('user_type')) {
            $query->where('user_type', $request->user_type);
        }

        if ($request->filled('search')) {
            $query->where(function ($q) use ($request) {
                $q->where('name', 'like', '%'.$request->search.'%')
                    ->orWhere('email', 'like', '%'.$request->search.'%');
            });
        }

        $safety->applyFilter($query, $validated['account_filter'] ?? null);

        $users = $query->orderBy('created_at', 'desc')->paginate($perPage);
        $users->getCollection()->each(function (User $user) use ($safety) {
            $user->setAttribute('suspicion_reasons', $safety->reasons($user));
        });
        $userCount = User::whereIn('user_type', User::USER_TYPES)->count();

        return view('admin.clients.index', compact('users', 'userCount', 'perPage'));
    }

    public function show(User $client)
    {
        $client->loadCount(['orders', 'abandonedCarts'])
            ->loadSum([
                'orders as paid_orders_total' => fn ($query) => $query->where('payment_status', 'paid'),
            ], 'total')
            ->loadSum('orders as orders_discount_total', 'discount')
            ->loadMax('orders as last_order_at', 'created_at');

        return view('admin.clients.show', compact('client'));
    }

    public function updateBirthDate(Request $request, User $client)
    {
        abort_unless($request->user()->isMasterAdmin(), 403);
        $validated = $request->validate(['birth_date' => ['nullable', 'date_format:Y-m-d', 'before_or_equal:today']]);
        $client->update(['birth_date' => $validated['birth_date'] ?? null]);

        return back()->with('success', 'Data de nascimento atualizada com sucesso.');
    }

    public function orders(User $client)
    {
        $orders = $client->orders()
            ->with('cupon:id,codigo')
            ->latest()
            ->paginate(10);

        return view('admin.clients.partials.orders', compact('client', 'orders'));
    }

    public function abandonedCarts(User $client)
    {
        $carts = $client->abandonedCarts()
            ->latest('abandoned_at')
            ->paginate(10);

        return view('admin.clients.partials.abandoned-carts', compact('client', 'carts'));
    }
}

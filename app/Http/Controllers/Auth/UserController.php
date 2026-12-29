<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use App\Models\Order;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Illuminate\Validation\Rules\Password;
use App\Models\PaymentMethod;
use App\Mail\PasswordChangedMail;
use App\Rules\CustomerDocumentRule;
use App\Support\CustomerDocument;
use App\Support\CountrySupport;
use App\Services\Dhl\DhlProductMeasurementEstimator;
use App\Services\ProfilePhotoService;

class UserController extends Controller
{
    // Painel do usuário
    public function dashboard()
    {
        $user = Auth::user();

        $ordersCount = Order::where('user_id', $user->id)->count();
        $orders = Order::where('user_id', $user->id)
            ->latest()
            ->limit(5)
            ->get(['id', 'created_at', 'payment_method', 'status']);

        $userHistory = \App\Models\Product::query()
            ->inActiveCategory()
            ->where('products.status', 1)
            ->where('products.is_outlet', false)
            ->with(['brand', 'translations'])
            ->join('product_views_history', 'products.id', '=', 'product_views_history.product_id')
            ->where('product_views_history.user_id', $user->id)
            ->orderByDesc('product_views_history.updated_at')
            ->select('products.*')
            ->limit(12)
            ->get()
            ->unique('id')
            ->values();

        return view('users.dashboard', compact('user', 'orders', 'ordersCount', 'userHistory'));
    }

    public function edit()
    {
        $user = Auth::user();
        return view('users.profile', compact('user'));
    }

    public function update(Request $request, ProfilePhotoService $photos)
    {
        /** @var \App\Models\User $user */
        $user = Auth::user();

        $country = CountrySupport::normalizeForStorage($request->input('country', $user->country));
        $request->merge([
            'country' => $country,
            'phone_country' => preg_replace('/\D+/', '', (string) $request->input('phone_country', $user->phone_country)),
        ]);

        $documentType = CustomerDocument::inferType(
            $request->input('document_type'),
            $request->input('document'),
            $request->input('phone_country', $user->phone_country)
        );
        $request->merge([
            'document_type' => $documentType,
            'document' => CustomerDocument::format($request->input('document'), $documentType),
        ]);

        // 1. Validação (Aumentei o max de country para 100 conforme sua nova migration)
        $request->validate([
            'birth_date' => ['nullable', 'date_format:Y-m-d', 'before_or_equal:today'],
            'name' => 'required|string|max:255',
            'email' => 'required|email|max:255|unique:users,email,' . $user->id,
            'country' => ['nullable', 'string', 'max:100', function (string $attribute, mixed $value, \Closure $fail): void {
                if ($value !== null && $value !== '' && ! CountrySupport::isSupported($value)) {
                    $fail('Selecione um país válido.');
                }
            }],
            'address' => 'nullable|string|max:255',
            'number' => 'nullable|string|max:20',
            'district' => 'nullable|string|max:255',
            'complement' => 'nullable|string|max:255',
            'city' => 'nullable|string|max:255',
            'state' => 'nullable|string|max:255',
            'document_type' => ['required', 'string', 'in:'.implode(',', CustomerDocument::types())],
            'document' => ['required', 'string', 'max:30', new CustomerDocumentRule($documentType)],
            'postal_code' => 'nullable|string|max:20',
            'cep' => 'nullable|string|max:20',
            'phone_country' => ['nullable', 'string', 'regex:/^\d{1,6}$/'],
            'phone_number' => ['nullable', 'string', 'regex:/^[0-9\s()+\-]{7,20}$/'],
            'profile_photo' => ['nullable', 'image', 'mimes:jpeg,jpg,png,webp', 'max:5120'],
            'remove_profile_photo' => ['nullable', 'boolean'],
        ]);

        // 2. Coleta os dados básicos
        $data = $request->only(['birth_date', 'name', 'email', 'country', 'address', 'number', 'district', 'complement', 'city', 'state', 'document', 'document_type', 'additional_info']);

        // 3. Sincroniza o CEP / Postal Code
        if ($request->filled('postal_code')) {
            $data['cep'] = $request->postal_code;
        } elseif ($request->filled('cep')) {
            $data['cep'] = $request->cep;
        }

        // 4. Ajuste do Telefone (Remove o + se existir)
        if ($request->filled('phone_country')) {
            $data['phone_country'] = str_replace('+', '', $request->phone_country);
        }
        if ($request->filled('phone_number')) {
            $data['phone_number'] = $request->phone_number;
        }

        // 5. Ajuste de Compatibilidade para Integrações (Dica de Ouro do print)
        // Isso garante que campos de entrega também sejam preenchidos
        $data['shipping_address'] = $request->address;
        $data['shipping_address_number'] = $request->number;
        $data['shipping_complement'] = $request->complement;
        $data['shipping_district'] = $request->district;
        $data['shipping_city'] = $request->city;
        $data['shipping_state'] = $request->state;
        $data['shipping_postal_code'] = $data['cep'] ?? null;

        // 6. Ajuste do 'already_registered' (booleano)
        $data['already_registered'] = $request->already_registered == '1' || $request->already_registered == 'si' ? 1 : 0;

        // 7. Tentativa de Salvamento com Log de Erro
        try {
            $user->update($data);

            if ($request->boolean('remove_profile_photo')) {
                $photos->remove($user);
            } elseif ($request->hasFile('profile_photo')) {
                $photos->replace($user, $request->file('profile_photo'));
            }

            if (
                filled($data['address'] ?? null)
                && filled($data['number'] ?? null)
                && (CountrySupport::usesDhl($data['country'] ?? null) || filled($data['district'] ?? null))
            ) {
                $addressData = [
                    'label' => 'Endereço principal',
                    'country' => $data['country'] ?: CountrySupport::BRAZIL,
                    'postal_code' => $data['cep'] ?? null,
                    'state' => $data['state'] ?? null,
                    'city' => $data['city'] ?? null,
                    'street' => $data['address'],
                    'number' => $data['number'],
                    'district' => $data['district'],
                    'complement' => $data['complement'] ?? null,
                    'is_default' => true,
                ];

                $defaultAddress = $user->addresses()->where('is_default', true)->first();
                if ($defaultAddress) {
                    $defaultAddress->update($addressData);
                } else {
                    $user->addresses()->update(['is_default' => false]);
                    $user->addresses()->create($addressData);
                }
            }

            return back()->with('success', 'Perfil atualizado com sucesso!');
        } catch (\Throwable $exception) {
            Log::error('Não foi possível atualizar o perfil do usuário.', [
                'user_id' => $user->id,
                'exception' => $exception->getMessage(),
            ]);

            return back()
                ->withErrors(['msg' => 'Não foi possível atualizar o perfil agora. Tente novamente.'])
                ->withInput();
        }
    }

    public function editPassword()
    {
        return view('users.password');
    }

    public function updatePassword(Request $request)
    {
        $validated = $request->validate([
            'current_password' => ['required', 'current_password'],
            'password' => [
                'required',
                'confirmed',
                'different:current_password',
                'max:72',
                Password::min(8)->letters()->numbers(),
            ],
        ], [
            'current_password.required' => 'Informe sua senha atual.',
            'current_password.current_password' => 'A senha atual informada está incorreta.',
            'password.required' => 'Informe a nova senha.',
            'password.confirmed' => 'A confirmação da nova senha não confere.',
            'password.different' => 'A nova senha deve ser diferente da senha atual.',
            'password.min' => 'A nova senha deve ter pelo menos 8 caracteres.',
            'password.max' => 'A nova senha deve ter no máximo 72 caracteres.',
            'password.letters' => 'A nova senha deve conter pelo menos uma letra.',
            'password.numbers' => 'A nova senha deve conter pelo menos um número.',
        ]);

        /** @var \App\Models\User $user */
        $user = $request->user();
        $user->password = Hash::make($validated['password']);
        $user->setRememberToken(Str::random(60));
        $user->save();

        $request->session()->regenerate();

        try {
            Mail::to($user->email)->send(new PasswordChangedMail($user));
        } catch (\Throwable $exception) {
            Log::error('Não foi possível enviar o aviso de alteração de senha.', [
                'user_id' => $user->id,
                'exception' => $exception,
            ]);

            return redirect()
                ->route('user.password.edit')
                ->with('success', 'Senha alterada com sucesso!')
                ->with('warning', 'A senha foi atualizada, mas não conseguimos enviar o e-mail de confirmação agora.');
        }

        return redirect()
            ->route('user.password.edit')
            ->with('success', 'Senha alterada com sucesso! Enviamos uma confirmação para o seu e-mail.');
    }

    public function orders()
    {
        $user = Auth::user();
        $orders = Order::where('user_id', $user->id)
            ->latest()
            ->paginate(20);

        return view('users.orders', compact('orders'));
    }

    public function showOrder($id, DhlProductMeasurementEstimator $dhlMeasurements)
    {
        $user = Auth::user();

        // Busca o pedido com os itens
        $order = Order::with([
            'items.product.brand:id,name',
            'items.product.category:id,name',
            'items.product.subcategory:id,name',
            'items.product.categoriasFilhas:id,name',
            'receipt', 'cupon', 'orderNotes', 'paymentTransactions', 'stockReservations', 'paymentProofs',
        ])->where('id', $id)->where('user_id', $user->id)->firstOrFail();

        $order->items->each(function ($item) use ($dhlMeasurements): void {
            $hasSnapshot = min(
                (float) $item->shipping_weight_kg,
                (float) $item->shipping_length_cm,
                (float) $item->shipping_width_cm,
                (float) $item->shipping_height_cm,
            ) > 0;

            if ($hasSnapshot) {
                $measurement = [
                    'profile' => (string) $item->shipping_profile,
                    'weight' => (float) $item->shipping_weight_kg,
                    'length' => (float) $item->shipping_length_cm,
                    'width' => (float) $item->shipping_width_cm,
                    'height' => (float) $item->shipping_height_cm,
                    'estimated' => (bool) $item->shipping_measurement_estimated,
                ];
            } elseif ($item->product) {
                $measurement = $dhlMeasurements->forProduct($item->product, true);
            } else {
                $measurement = null;
            }

            $item->setAttribute('dhl_shipping_measurement', $measurement);
        });

        // BUSCA AS CONTAS BANCÁRIAS
        // Removi o 'status' para evitar o erro de coluna não encontrada
        $bankAccounts = PaymentMethod::whereNotNull('bank_details')->get();

        // PASSA AS DUAS VARIÁVEIS PARA A VIEW
        return view('users.order', compact('order', 'bankAccounts'));
    }

    // Os cupons são tratados por CuponUserController + CuponService (rotas user.cupons.*).

    public function checkoutSuccess(Request $request)
    {
        session()->forget('cart');

        $whatsappNumber = config('services.support_whatsapp');
        return redirect()->away("https://wa.me/{$whatsappNumber}?text=Pedido finalizado");
    }

    public function destroy(Request $request)
    {
        $request->validate(['password' => ['required']]);
        $user = Auth::user();

        if (!Hash::check($request->password, $user->password)) {
            return back()->withErrors(['password' => 'Senha incorreta']);
        }

        Auth::logout();
        $user->delete();

        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return redirect('/')->with('status', 'Conta deletada com sucesso.');
    }
}

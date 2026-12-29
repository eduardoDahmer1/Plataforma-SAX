<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\AdminActivity;
use App\Services\ProfilePhotoService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\Rule;

class ProfileController extends Controller
{
    public function show(Request $request)
    {
        $admin = $request->user();
        $recentActivities = AdminActivity::where('admin_id', $admin->getKey())
            ->latest('created_at')
            ->limit(10)
            ->get();

        return view('admin.profile.show', compact('admin', 'recentActivities'));
    }

    public function update(Request $request, ProfilePhotoService $photos)
    {
        $admin = $request->user();
        $validated = $request->validate([
            'birth_date' => ['nullable', 'date_format:Y-m-d', 'before_or_equal:today'],
            'name' => ['required', 'string', 'max:255'],
            'email' => ['required', 'email', 'max:255', Rule::unique('users', 'email')->ignore($admin->getKey())],
            'profile_photo' => ['nullable', 'image', 'mimes:jpeg,jpg,png,webp', 'max:5120'],
            'remove_profile_photo' => ['nullable', 'boolean'],
        ]);

        try {
            $admin->update([
                'birth_date' => $request->has('birth_date') ? ($validated['birth_date'] ?? null) : $admin->birth_date,
                'name' => $validated['name'],
                'email' => $validated['email'],
            ]);

            if ($request->boolean('remove_profile_photo')) {
                $photos->remove($admin);
            } elseif ($request->hasFile('profile_photo')) {
                $photos->replace($admin, $request->file('profile_photo'));
            }
        } catch (\Throwable $exception) {
            Log::error('Não foi possível atualizar o perfil administrativo.', [
                'admin_id' => $admin->getKey(),
                'exception' => $exception->getMessage(),
            ]);

            return back()->with('error', 'Não foi possível atualizar o perfil agora. Tente novamente.');
        }

        return back()->with('success', 'Perfil administrativo atualizado com sucesso.');
    }
}

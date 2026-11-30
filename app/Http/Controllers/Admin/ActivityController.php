<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\AdminActivity;
use App\Models\User;
use Illuminate\Http\Request;

class ActivityController extends Controller
{
    public function index(Request $request)
    {
        $validated = $request->validate([
            'admin_id' => ['nullable', 'integer', 'exists:users,id'],
            'category' => ['nullable', 'string', 'max:30'],
        ]);

        $query = AdminActivity::query()->with('admin:id,name,profile_photo_path');

        if (! empty($validated['admin_id'])) {
            $query->where('admin_id', $validated['admin_id']);
        }

        if (! empty($validated['category'])) {
            $query->where('category', $validated['category']);
        }

        $activities = $query->latest('created_at')->paginate(30)->withQueryString();
        $admins = User::whereIn('user_type', [User::TYPE_ADMIN_MASTER, User::TYPE_ADMIN_EDITOR])
            ->orderBy('name')
            ->get(['id', 'name']);
        $categories = AdminActivity::query()->distinct()->orderBy('category')->pluck('category');

        return view('admin.activities.index', compact('activities', 'admins', 'categories'));
    }
}

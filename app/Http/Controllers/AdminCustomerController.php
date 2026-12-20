<?php

namespace App\Http\Controllers;

use App\Models\User;
use Illuminate\Http\Request;

class AdminCustomerController extends Controller
{
    public function index(Request $request)
    {
        $term = $request->validate(['q' => ['nullable', 'string', 'max:100']])['q'] ?? null;
        $customers = User::where('role', 'customer')->withCount('orders')->latest()
            ->when($term, fn ($query) => $query->where(fn ($query) => $query
                ->where('name', 'like', "%{$term}%")
                ->orWhere('email', 'like', "%{$term}%")))
            ->paginate(20)->withQueryString();

        return response()->json($customers);
    }
}

<?php

namespace App\Http\Controllers;

use App\Models\SellerApplication;
use App\Models\Store;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class AdminSellerApplicationController extends Controller
{
    public function index()
    {
        return view('admin.seller-applications.index', [
            'applications' => SellerApplication::with('user:id,name,email')->latest()->paginate(20),
        ]);
    }

    public function decide(Request $request, SellerApplication $application)
    {
        $data = $request->validate([
            'decision' => ['required', 'in:approved,rejected'],
            'review_note' => ['nullable', 'string', 'max:1000'],
        ]);
        abort_unless($application->status === 'pending', 409, 'This application has already been reviewed.');
        DB::transaction(function () use ($application, $data, $request) {
            $locked = SellerApplication::query()->lockForUpdate()->findOrFail($application->id);
            abort_unless($locked->status === 'pending', 409, 'This application has already been reviewed.');
            $locked->update([
                'status' => $data['decision'], 'reviewed_by' => $request->user()->id,
                'review_note' => $data['review_note'] ?? null, 'reviewed_at' => now(),
            ]);
            if ($data['decision'] === 'approved') {
                Store::create([
                    'user_id' => $locked->user_id, 'name' => $locked->store_name,
                    'slug' => $locked->store_slug, 'description' => $locked->description,
                    'address' => $locked->store_address,
                    'photo_path' => $locked->shop_photo_path, 'status' => 'active',
                ]);
                $locked->user()->update(['role' => 'seller']);
            }
        });

        if ($request->expectsJson()) {
            return response()->json(['message' => 'Seller application '.$data['decision'].'.']);
        }

        return back()->with('success', 'Seller application '.$data['decision'].'.');
    }
}

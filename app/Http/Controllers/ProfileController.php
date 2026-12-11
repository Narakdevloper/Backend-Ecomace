<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;

class ProfileController extends Controller
{
    // GET /api/profile
    public function show(Request $request)
    {
        return response()->json([
            'status' => true,
            'user'   => $this->format($request->user()),
        ], 200);
    }

    // POST /api/profile  (multipart/form-data)
    // Use POST (not PUT) because PHP does not parse multipart bodies on PUT.
    public function update(Request $request)
    {
        $user = $request->user();

        $data = $request->validate([
            'name'  => 'sometimes|required|string|max:255',
            'phone' => 'sometimes|nullable|string|max:30',
            'image' => 'sometimes|image|mimes:jpg,jpeg,png,webp|max:2048', // 2MB
        ]);

        if ($request->hasFile('image')) {
            // delete the old picture so storage doesn't fill up
            if ($user->image) {
                Storage::disk('public')->delete($user->image);
            }
            $data['image'] = $request->file('image')->store('profiles', 'public');
        }

        $user->update($data);

        return response()->json([
            'status'  => true,
            'message' => 'Profile updated successfully',
            'user'    => $this->format($user->fresh()),
        ], 200);
    }

    private function format($user): array
    {
        return [
            'id'    => $user->id,
            'name'  => $user->name,
            'email' => $user->email,
            'phone' => $user->phone,
            'image' => $user->image ? asset('storage/' . $user->image) : null,
        ];
    }
}
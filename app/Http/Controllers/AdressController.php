<?php

namespace App\Http\Controllers;

use App\Models\Adress;
use App\Http\Requests\Address\StoreAddressRequest;

class AdressController extends Controller
{

    public function index()
    {
        $addresses = Adress::where('user_id', auth()->id())->get();
        return response()->json($addresses, 200);
    }

    /**
     * POST /api/addresses
     */
    public function store(StoreAddressRequest $request)
    {
        $data = $request->validated();

        $data['user_id'] = auth()->id();

        $address = Adress::create($data);
        return response()->json($address, 201);
    }

    /**
     * PUT /api/addresses/{adress}
     */
    public function update(StoreAddressRequest $request, Adress $adress)
    {

        abort_if($adress->user_id !== auth()->id(), 403, 'Forbidden');

        $data = $request->validated();
        unset($data['user_id']);

        $adress->update($data);
        return response()->json($adress, 200);
    }


    public function destroy(Adress $adress)
    {
        abort_if($adress->user_id !== auth()->id(), 403, 'Forbidden');

        $adress->delete();
        return response()->json(null, 204);
    }
}
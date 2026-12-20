<?php

namespace App\Http\Controllers;

use App\Models\SellerApplication;
use Illuminate\Support\Facades\Storage;

class AdminSellerIdCardController extends Controller
{
    public function show(SellerApplication $application)
    {
        abort_unless($application->id_card_path, 404);

        return Storage::disk('local')->response($application->id_card_path);
    }
}

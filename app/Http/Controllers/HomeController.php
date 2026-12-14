<?php

namespace App\Http\Controllers;

use App\Models\Build;
use Illuminate\View\View;

class HomeController extends Controller
{
    public function index(): View
    {
        $featuredBuilds = Build::query()
            ->where('is_public', true)
            ->where('is_complete', true)
            ->whereNotNull('photo_path')
            ->with('user:id,name')
            ->withCount('products')
            ->latest('updated_at')
            ->limit(10)
            ->get();

        return view('home', compact('featuredBuilds'));
    }
}

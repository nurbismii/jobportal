<?php

namespace App\Http\Controllers;

use App\Models\Lowongan;
use App\Models\Pengumuman;
use Illuminate\Http\Response;

class SitemapController extends Controller
{
    public function __invoke(): Response
    {
        return response()->view('seo.sitemap', [
            'pages' => ['beranda', 'lowongan-kerja.index', 'pengumuman.index', 'bantuan.index'],
            'lowongans' => Lowongan::openForPublicListing()->select('id', 'updated_at')->lazyById(),
            'pengumumans' => Pengumuman::select('id', 'updated_at')->lazyById(),
        ], 200, ['Content-Type' => 'application/xml; charset=UTF-8']);
    }
}

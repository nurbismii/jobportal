@php echo '<?xml version="1.0" encoding="UTF-8"?>'; @endphp
<urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9">
    @foreach ($pages as $page)
        <url><loc>{{ route($page) }}</loc></url>
    @endforeach
    @foreach (['lowongan-kerja.show' => $lowongans, 'pengumuman.show' => $pengumumans] as $route => $items)
        @foreach ($items as $item)
            <url>
                <loc>{{ route($route, $item->id) }}</loc>
                @if ($item->updated_at)
                    <lastmod>{{ $item->updated_at->toAtomString() }}</lastmod>
                @endif
            </url>
        @endforeach
    @endforeach
</urlset>

@foreach ($sources as $source => $articles)
    @php([$name, $url] = App\Support\SchoolArchiveCatalog::SOURCES[$source])
    <a href="{{ $url }}">{{ $name }}, {{ $articles }}</a>@unless ($loop->last) · @endunless
@endforeach

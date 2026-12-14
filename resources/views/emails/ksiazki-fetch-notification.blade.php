@if ($errorMessage !== null)
Wystąpił błąd podczas pobierania książek z ksiazki.pl (books:fetch-ksiazki):

{!! $errorMessage !!}
@else
Dodano nowe książki z ksiazki.pl ({{ count($addedBooks) }}):

@foreach ($addedBooks as $book)
- {!! $book->title !!} ({!! $book->author !!})@if ($book->book_url) — {!! $book->book_url !!}@endif

@endforeach
@if (count($warnings) > 0)

Ostrzeżenia podczas pobierania szczegółów:
@foreach ($warnings as $warning)
- {!! $warning !!}
@endforeach
@endif
@endif

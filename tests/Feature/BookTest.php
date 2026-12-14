<?php

use App\Mail\KsiazkiFetchNotification;
use App\Models\Book;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Inertia\Testing\AssertableInertia as Assert;

uses(RefreshDatabase::class);

test('renders the books list on home page with stats', function () {
    Book::factory()->count(3)->create(['is_purchased' => false]);
    Book::factory()->count(2)->purchased()->create();

    $response = $this->get('/');

    $response->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('Books/Index')
            ->has('books')
            ->has('stats', fn (Assert $stats) => $stats
                ->where('purchased', 2)
                ->etc()
            )
        );
});

test('can toggle a book purchased status', function () {
    $book = Book::factory()->create(['is_purchased' => false]);

    $response = $this->patch("/books/{$book->id}/toggle");

    $response->assertRedirect();
    expect($book->fresh()->is_purchased)->toBeTrue();

    $this->patch("/books/{$book->id}/toggle");
    expect($book->fresh()->is_purchased)->toBeFalse();
});

test('can explicitly update a book purchased status', function () {
    $book = Book::factory()->create(['is_purchased' => false]);

    $response = $this->patch("/books/{$book->id}", [
        'is_purchased' => true,
    ]);

    $response->assertRedirect();
    expect($book->fresh()->is_purchased)->toBeTrue();
});

test('can store a new book', function () {
    $response = $this->post('/books', [
        'title' => 'Cyrk Skalskiego',
        'author' => 'Bohdan Arct',
        'details' => '(wyd. Bellona) 2024',
        'is_purchased' => true,
    ]);

    $response->assertRedirect();
    $this->assertDatabaseHas('books', [
        'title' => 'Cyrk Skalskiego',
        'author' => 'Bohdan Arct',
        'is_purchased' => true,
    ]);
});

test('books:enrich command enriches books with payload data', function () {
    Book::factory()->create([
        'title' => 'Na kursie wolność',
        'author' => 'Edward Obertyński',
    ]);

    $this->artisan('books:enrich')->assertSuccessful();

    $this->assertDatabaseHas('books', [
        'title' => 'Na kursie wolność',
    ]);

    $book = Book::where('title', 'Na kursie wolność')->first();
    expect($book->book_url)->not->toBeNull()
        ->and($book->description)->not->toBeNull();
});

test('books:fetch-rss adds new books from RSS feed and sets details to addition date', function () {
    $rssXml = <<<'XML'
<?xml version="1.0" encoding="UTF-8"?>
<rss version="2.0" xmlns:content="http://purl.org/rss/1.0/modules/content/">
<channel>
    <title>Seria: Żółty Tygrys | Wydawnictwo Bellona</title>
    <item>
        <title>Zupełnie Nowy Tom Tygrysa</title>
        <link>https://www.bellona.pl/tytul/zupelnie-nowy-tom/</link>
        <description><![CDATA[Krótki opis nowego tomu.]]></description>
        <content:encoded><![CDATA[<p>Szczegółowy opis nowego tomu w serii.</p><p>Artykuł pochodzi z serwisu Bellona.</p>]]></content:encoded>
    </item>
</channel>
</rss>
XML;

    Http::fake([
        'https://www.bellona.pl/seria/tygrys/feed/' => Http::response($rssXml, 200),
        'https://www.bellona.pl/tytul/zupelnie-nowy-tom/' => Http::response('<html><head><meta property="og:image" content="https://www.bellona.pl/img.jpg" /></head><body><a href="https://www.bellona.pl/autor/jan-kowalski/">Jan Kowalski</a></body></html>', 200),
    ]);

    $this->artisan('books:fetch-rss')->assertSuccessful();

    $this->assertDatabaseHas('books', [
        'title' => 'Zupełnie Nowy Tom Tygrysa',
        'author' => 'Jan Kowalski',
        'details' => now()->format('Y-m-d'),
        'book_url' => 'https://www.bellona.pl/tytul/zupelnie-nowy-tom/',
    ]);

    $book = Book::where('title', 'Zupełnie Nowy Tom Tygrysa')->first();
    expect($book->details)->toBe(now()->format('Y-m-d'))
        ->and($book->description)->toContain('Szczegółowy opis nowego tomu w serii.');
});

test('books:fetch-ksiazki adds new books from ksiazki.pl JSON-LD with details, cover, and addition date', function () {
    $this->travelTo('2026-12-14 14:00:00');
    Http::preventStrayRequests();
    Mail::fake();

    $listUrl = 'https://ksiazki.pl/2-strona-glowna?q=Serie-%C5%BB%C3%B3%C5%82ty+Tygrys&order=product.date_add.desc';
    $productUrl = 'https://ksiazki.pl/ii-wojna-swiatowa/25549-tak-zginal-orp-orkan-9788311189898.html';
    $imageUrl = 'https://ksiazki.pl/523767-product_main_2x/tak-zginal-orp-orkan.jpg';

    $listHtml = <<<'HTML'
<!doctype html>
<html>
<head>
<script type="application/ld+json">
  {
    "@context": "https://schema.org",
    "@type": "ItemList",
    "itemListElement": [
      {
        "@type": "ListItem",
        "position": 1,
        "name": "Tak zginął ORP &quot;Orkan&quot;",
        "url": "https://ksiazki.pl/ii-wojna-swiatowa/25549-tak-zginal-orp-orkan-9788311189898.html"
      }
    ]
  }
</script>
</head>
<body></body>
</html>
HTML;

    $productHtml = <<<'HTML'
<!doctype html>
<html>
<head>
<script type="application/ld+json">
  {
    "@context": "https://schema.org/",
    "@type": "Product",
    "name": "Tak zginął ORP &quot;Orkan&quot;",
    "description": "ORP „Orkan” – jeden z niszczycieli okresu II wojny światowej, przekazany przez Brytyjczyków Polskiej Marynarce Wojennej w grudniu 1942 roku.",
    "category": "II Wojna Światowa",
    "image" :"https://ksiazki.pl/523767-home_default/tak-zginal-orp-orkan.jpg",    "sku": "9788311189898",
    "mpn": "9788311189898"
    ,"gtin13": "9788311189898"
        ,
    "brand": {
      "@type": "Brand",
      "name": "Bellona"
    }
                ,
    "offers": {
      "@type": "Offer",
      "priceCurrency": "PLN",
      "name": "Tak zginął ORP &quot;Orkan&quot;",
      "price": "8.7",
      "url": "https://ksiazki.pl/ii-wojna-swiatowa/25549-tak-zginal-orp-orkan-9788311189898.html",
      "priceValidUntil": "2026-12-29",
              "image": ["https://ksiazki.pl/523767-product_main_2x/tak-zginal-orp-orkan.jpg"],
            "sku": "9788311189898",
      "mpn": "9788311189898",
      "gtin13": "9788311189898",                  "availability": "https://schema.org/InStock",
      "seller": {
        "@type": "Organization",
        "name": "Ksiazki.pl"
      }
    }
  }
</script>
</head>
<body>
  <dl class="data-sheet">
    <dt class="name">Autor</dt>
    <dd class="value">Zbigniew Damski</dd>
  </dl>
</body>
</html>
HTML;

    Http::fake([
        $listUrl => Http::response($listHtml, 200),
        $productUrl => Http::response($productHtml, 200),
        $imageUrl => Http::response('fake-jpeg-binary-content', 200),
    ]);

    $expectedImageFile = public_path('images/books/ksiazki_9788311189898.jpg');

    try {
        $this->artisan('books:fetch-ksiazki')->assertSuccessful();

        $this->assertDatabaseHas('books', [
            'title' => 'Tak zginął ORP "Orkan"',
            'author' => 'Zbigniew Damski',
            'details' => '2026-12-14',
            'book_url' => $productUrl,
            'image_url' => $imageUrl,
            'image_path' => '/images/books/ksiazki_9788311189898.jpg',
            'is_purchased' => false,
        ]);

        $book = Book::where('title', 'Tak zginął ORP "Orkan"')->first();
        expect($book->description)->toContain('jeden z niszczycieli okresu II wojny światowej')
            ->and(file_exists($expectedImageFile))->toBeTrue();

        Mail::assertSent(KsiazkiFetchNotification::class, function (KsiazkiFetchNotification $mail) {
            $mail->assertSeeInText('Tak zginął ORP "Orkan"');
            $mail->assertSeeInText('Zbigniew Damski');

            return $mail->hasTo('zort@zort.eu')
                && $mail->mailer === 'sendmail'
                && count($mail->addedBooks) === 1
                && $mail->addedBooks[0]->title === 'Tak zginął ORP "Orkan"'
                && $mail->errorMessage === null;
        });
    } finally {
        if (file_exists($expectedImageFile)) {
            @unlink($expectedImageFile);
        }
    }
});

test('books:fetch-ksiazki skips books already in database without fetching product details', function () {
    Http::preventStrayRequests();
    Mail::fake();

    Book::factory()->create([
        'title' => 'Tak zginął ORP „Orkan”',
        'author' => 'Zbigniew Damski',
    ]);

    $listUrl = 'https://ksiazki.pl/2-strona-glowna?q=Serie-%C5%BB%C3%B3%C5%82ty+Tygrys&order=product.date_add.desc';
    $productUrl = 'https://ksiazki.pl/ii-wojna-swiatowa/25549-tak-zginal-orp-orkan-9788311189898.html';

    $listHtml = <<<'HTML'
<script type="application/ld+json">
  {
    "@context": "https://schema.org",
    "@type": "ItemList",
    "itemListElement": [
      {
        "@type": "ListItem",
        "position": 1,
        "name": "Tak zginął ORP &quot;Orkan&quot;",
        "url": "https://ksiazki.pl/ii-wojna-swiatowa/25549-tak-zginal-orp-orkan-9788311189898.html"
      }
    ]
  }
</script>
HTML;

    Http::fake([
        $listUrl => Http::response($listHtml, 200),
    ]);

    $this->artisan('books:fetch-ksiazki')->assertSuccessful();

    expect(Book::count())->toBe(1);
    Http::assertNotSent(fn ($request) => $request->url() === $productUrl);
    Mail::assertNothingSent();
});

test('books:fetch-ksiazki fails gracefully when ksiazki.pl returns HTTP error', function () {
    Http::preventStrayRequests();
    Mail::fake();

    $listUrl = 'https://ksiazki.pl/2-strona-glowna?q=Serie-%C5%BB%C3%B3%C5%82ty+Tygrys&order=product.date_add.desc';

    Http::fake([
        $listUrl => Http::response('Forbidden', 403),
    ]);

    $this->artisan('books:fetch-ksiazki')
        ->expectsOutput('Błąd pobierania strony ksiazki.pl. Status HTTP: 403')
        ->assertFailed();

    expect(Book::count())->toBe(0);
    Mail::assertSent(KsiazkiFetchNotification::class, function (KsiazkiFetchNotification $mail) {
        $mail->assertSeeInText('Błąd pobierania strony ksiazki.pl. Status HTTP: 403');

        return $mail->hasTo('zort@zort.eu')
            && $mail->mailer === 'sendmail'
            && $mail->errorMessage === 'Błąd pobierania strony ksiazki.pl. Status HTTP: 403';
    });
});

test('books:fetch-ksiazki reports Cloudflare block when ksiazki.pl returns a challenge page', function () {
    Http::preventStrayRequests();
    Mail::fake();

    $listUrl = 'https://ksiazki.pl/2-strona-glowna?q=Serie-%C5%BB%C3%B3%C5%82ty+Tygrys&order=product.date_add.desc';

    Http::fake([
        $listUrl => Http::response('<html><head><title>Just a moment...</title></head></html>', 403, ['cf-mitigated' => 'challenge']),
    ]);

    $this->artisan('books:fetch-ksiazki')
        ->expectsOutput('Strona ksiazki.pl zablokowała zapytanie przez ochronę antybotową Cloudflare (HTTP 403).')
        ->assertFailed();

    expect(Book::count())->toBe(0);
    Mail::assertSent(KsiazkiFetchNotification::class, function (KsiazkiFetchNotification $mail) {
        return $mail->hasTo('zort@zort.eu')
            && $mail->mailer === 'sendmail'
            && str_contains((string) $mail->errorMessage, 'Cloudflare (HTTP 403)');
    });
});

test('books:fetch-ksiazki imports books from a JSON-LD file and stops fetching product pages after a Cloudflare block', function () {
    Http::preventStrayRequests();

    Book::factory()->create(['title' => 'Reduta „Skrzyżowanie”']);

    $listJson = <<<'JSON'
{
  "@context": "https://schema.org",
  "@type": "ItemList",
  "itemListElement": [
    {"@type": "ListItem", "position": 1, "name": "Tak zginął ORP &quot;Orkan&quot;", "url": "https://ksiazki.pl/ii-wojna-swiatowa/25549-tak-zginal-orp-orkan-9788311189898.html"},
    {"@type": "ListItem", "position": 2, "name": "Reduta &quot;Skrzyżowanie&quot;", "url": "https://ksiazki.pl/ii-wojna-swiatowa/25548-reduta-skrzyzowanie-9788311189812.html"},
    {"@type": "ListItem", "position": 3, "name": "Pięćdziesięciu z Dössel", "url": "https://ksiazki.pl/ii-wojna-swiatowa/25547-piecdziesieciu-z-dossel-9788311178885.html"}
  ]
}
JSON;

    $file = tempnam(sys_get_temp_dir(), 'ksiazki');
    file_put_contents($file, $listJson);

    Http::fake([
        'ksiazki.pl/*' => Http::response('<title>Just a moment...</title>', 403, ['cf-mitigated' => 'challenge']),
    ]);

    try {
        $this->artisan('books:fetch-ksiazki', ['--file' => $file])->assertSuccessful();
    } finally {
        @unlink($file);
    }

    expect(Book::count())->toBe(3);
    $this->assertDatabaseHas('books', [
        'title' => 'Tak zginął ORP "Orkan"',
        'book_url' => 'https://ksiazki.pl/ii-wojna-swiatowa/25549-tak-zginal-orp-orkan-9788311189898.html',
    ]);
    $this->assertDatabaseHas('books', ['title' => 'Pięćdziesięciu z Dössel']);
    Http::assertSentCount(1);
});

test('books:fetch-ksiazki fails when the import file does not exist', function () {
    Http::preventStrayRequests();

    $this->artisan('books:fetch-ksiazki', ['--file' => 'missing-ksiazki.json'])
        ->expectsOutput('Nie znaleziono pliku: missing-ksiazki.json')
        ->assertFailed();

    Http::assertNothingSent();
});

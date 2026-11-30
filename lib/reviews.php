<?php
declare(strict_types=1);

const GOOGLE_REVIEWS_SHARE_URL = 'https://share.google/mMoHvEHkiu30qDoO8';

interface ReviewsStore
{
    /** @return list<array{id:int,author:string,body:string,rating:int,from_google:bool,position:int}> */
    public function list(): array;

    public function create(string $author, string $body, int $rating, bool $fromGoogle): int;

    public function update(int $id, string $author, string $body, int $rating, bool $fromGoogle): bool;

    public function remove(int $id): bool;
}

function open_reviews_store(string $basePath): ReviewsStore
{
    $dir = dirname($basePath);
    if (!is_dir($dir)) {
        mkdir($dir, 0750, true);
    }

    if (sqlite_available()) {
        $sqlitePath = str_ends_with($basePath, '.sqlite') ? $basePath : $basePath . '.sqlite';
        return new SqliteReviewsStore($sqlitePath);
    }

    $jsonPath = str_ends_with($basePath, '.json') ? $basePath : $basePath . '.json';
    return new JsonReviewsStore($jsonPath);
}

function resolve_reviews_data_path(array $config): string
{
    if ($config['data_path'] !== '') {
        return dirname($config['data_path']) . '/opinie';
    }
    return app_root() . '/data/opinie';
}

function clean_review_body(mixed $value, int $max = 1200): ?string
{
    $text = trim((string) ($value ?? ''));
    $text = str_replace(["\r\n", "\r"], "\n", $text);
    $text = preg_replace("/[ \t]+\n/u", "\n", $text) ?? $text;
    $text = preg_replace("/\n{3,}/u", "\n\n", $text) ?? $text;
    $text = preg_replace('/[^\S\n]+/u', ' ', $text) ?? $text;
    $text = trim($text);
    if ($text === '' || mb_strlen($text) > $max) {
        return null;
    }
    if (preg_match('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u', $text)) {
        return null;
    }
    return $text;
}

function normalize_review_rating(mixed $value): ?int
{
    if (is_string($value) && trim($value) === '') {
        return null;
    }
    if (!is_numeric($value)) {
        return null;
    }
    $rating = (int) $value;
    if ($rating < 1 || $rating > 5) {
        return null;
    }
    return $rating;
}

function reviews_parse_from_google(mixed $value): bool
{
    if (is_bool($value)) {
        return $value;
    }
    if (is_int($value) || is_float($value)) {
        return ((int) $value) === 1;
    }
    $raw = strtolower(trim((string) $value));
    return in_array($raw, ['1', 'true', 'on', 'yes', 'tak'], true);
}

/**
 * @return array{author:string,body:string,rating:int,from_google:bool}|null
 */
function normalize_review_input(array $input): ?array
{
    $author = clean_text($input['author'] ?? '', 80);
    $body = clean_review_body($input['body'] ?? '', 1200);
    $rating = normalize_review_rating($input['rating'] ?? null);
    if ($author === null || $body === null || $rating === null) {
        return null;
    }
    return [
        'author' => $author,
        'body' => $body,
        'rating' => $rating,
        'from_google' => reviews_parse_from_google($input['from_google'] ?? false),
    ];
}

function reviews_stars_html(int $rating, string $class = 'reviews-stars'): string
{
    $rating = max(1, min(5, $rating));
    $out = '<span class="' . e($class) . '" aria-hidden="true">';
    for ($i = 1; $i <= 5; $i++) {
        $on = $i <= $rating ? ' is-on' : '';
        $out .= '<span class="reviews-star' . $on . '">★</span>';
    }
    return $out . '</span>';
}

function reviews_average_rating(array $items): ?float
{
    if ($items === []) {
        return null;
    }
    $sum = 0;
    foreach ($items as $item) {
        $sum += (int) ($item['rating'] ?? 0);
    }
    return round($sum / count($items), 1);
}

final class SqliteReviewsStore implements ReviewsStore
{
    private PDO $pdo;

    public function __construct(string $filePath)
    {
        $this->pdo = new PDO('sqlite:' . $filePath, null, null, [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        ]);
        $this->pdo->exec('PRAGMA foreign_keys = ON');
        $this->pdo->exec(
            'CREATE TABLE IF NOT EXISTS meta (
                key TEXT PRIMARY KEY,
                value TEXT NOT NULL
            )'
        );
        $this->pdo->exec(
            'CREATE TABLE IF NOT EXISTS reviews (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                author TEXT NOT NULL,
                body TEXT NOT NULL,
                rating INTEGER NOT NULL,
                from_google INTEGER NOT NULL DEFAULT 0,
                position INTEGER NOT NULL
            )'
        );
        $this->seedIfNeeded();
    }

    private function seedIfNeeded(): void
    {
        $stmt = $this->pdo->prepare('SELECT value FROM meta WHERE key = ?');
        $stmt->execute(['seeded']);
        if ($stmt->fetch()) {
            return;
        }
        $meta = $this->pdo->prepare('INSERT INTO meta (key, value) VALUES (?, ?)');
        $meta->execute(['seeded', '1']);
    }

    public function list(): array
    {
        $rows = $this->pdo
            ->query('SELECT id, author, body, rating, from_google, position FROM reviews ORDER BY position ASC, id ASC')
            ->fetchAll();
        $out = [];
        foreach ($rows as $row) {
            $out[] = [
                'id' => (int) $row['id'],
                'author' => (string) $row['author'],
                'body' => (string) $row['body'],
                'rating' => (int) $row['rating'],
                'from_google' => ((int) $row['from_google']) === 1,
                'position' => (int) $row['position'],
            ];
        }
        return $out;
    }

    public function create(string $author, string $body, int $rating, bool $fromGoogle): int
    {
        $max = (int) $this->pdo->query('SELECT COALESCE(MAX(position), 0) FROM reviews')->fetchColumn();
        $stmt = $this->pdo->prepare(
            'INSERT INTO reviews (author, body, rating, from_google, position) VALUES (?, ?, ?, ?, ?)'
        );
        $stmt->execute([$author, $body, $rating, $fromGoogle ? 1 : 0, $max + 1]);
        return (int) $this->pdo->lastInsertId();
    }

    public function update(int $id, string $author, string $body, int $rating, bool $fromGoogle): bool
    {
        $stmt = $this->pdo->prepare(
            'UPDATE reviews SET author = ?, body = ?, rating = ?, from_google = ? WHERE id = ?'
        );
        $stmt->execute([$author, $body, $rating, $fromGoogle ? 1 : 0, $id]);
        return $stmt->rowCount() === 1;
    }

    public function remove(int $id): bool
    {
        $stmt = $this->pdo->prepare('DELETE FROM reviews WHERE id = ?');
        $stmt->execute([$id]);
        return $stmt->rowCount() === 1;
    }
}

final class JsonReviewsStore implements ReviewsStore
{
    private string $filePath;

    public function __construct(string $filePath)
    {
        $this->filePath = $filePath;
        if (!is_file($filePath)) {
            $this->write([
                'seeded' => true,
                'next_id' => 1,
                'items' => [],
            ]);
        }
    }

    public function list(): array
    {
        $data = $this->read();
        $items = $data['items'];
        usort(
            $items,
            static function (array $a, array $b): int {
                $pos = ((int) $a['position']) <=> ((int) $b['position']);
                return $pos !== 0 ? $pos : ((int) $a['id']) <=> ((int) $b['id']);
            }
        );
        return array_map(
            static fn (array $row): array => [
                'id' => (int) $row['id'],
                'author' => (string) $row['author'],
                'body' => (string) $row['body'],
                'rating' => (int) $row['rating'],
                'from_google' => !empty($row['from_google']),
                'position' => (int) $row['position'],
            ],
            $items
        );
    }

    public function create(string $author, string $body, int $rating, bool $fromGoogle): int
    {
        $data = $this->read();
        $maxPos = 0;
        foreach ($data['items'] as $item) {
            $maxPos = max($maxPos, (int) $item['position']);
        }
        $id = (int) $data['next_id'];
        $data['items'][] = [
            'id' => $id,
            'author' => $author,
            'body' => $body,
            'rating' => $rating,
            'from_google' => $fromGoogle,
            'position' => $maxPos + 1,
        ];
        $data['next_id'] = $id + 1;
        $this->write($data);
        return $id;
    }

    public function update(int $id, string $author, string $body, int $rating, bool $fromGoogle): bool
    {
        $data = $this->read();
        $found = false;
        foreach ($data['items'] as &$item) {
            if ((int) $item['id'] === $id) {
                $item['author'] = $author;
                $item['body'] = $body;
                $item['rating'] = $rating;
                $item['from_google'] = $fromGoogle;
                $found = true;
                break;
            }
        }
        unset($item);
        if ($found) {
            $this->write($data);
        }
        return $found;
    }

    public function remove(int $id): bool
    {
        $data = $this->read();
        $before = count($data['items']);
        $data['items'] = array_values(array_filter(
            $data['items'],
            static fn (array $item): bool => (int) $item['id'] !== $id
        ));
        if (count($data['items']) === $before) {
            return false;
        }
        $this->write($data);
        return true;
    }

    /** @return array{seeded:bool,next_id:int,items:list<array<string,mixed>>} */
    private function read(): array
    {
        $raw = file_get_contents($this->filePath);
        $data = is_string($raw) ? json_decode($raw, true) : null;
        if (!is_array($data) || !isset($data['items']) || !is_array($data['items'])) {
            return ['seeded' => true, 'next_id' => 1, 'items' => []];
        }
        return [
            'seeded' => true,
            'next_id' => (int) ($data['next_id'] ?? 1),
            'items' => array_values($data['items']),
        ];
    }

    /** @param array{seeded:bool,next_id:int,items:list<array<string,mixed>>} $data */
    private function write(array $data): void
    {
        $dir = dirname($this->filePath);
        if (!is_dir($dir)) {
            mkdir($dir, 0750, true);
        }
        file_put_contents(
            $this->filePath,
            json_encode($data, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT),
            LOCK_EX
        );
    }
}

<?php
declare(strict_types=1);
// Run only with: php -S 127.0.0.1:8817 -t . tests/friend-discount-local-router.php
// Deliberately does not load bootstrap or expose any live API/config files.
if (PHP_SAPI !== 'cli-server' || ($_SERVER['REMOTE_ADDR'] ?? '') !== '127.0.0.1'
    || ($_SERVER['HTTP_HOST'] ?? '') !== '127.0.0.1:8817') {
    http_response_code(404);
    exit;
}
require_once __DIR__ . '/../api/friend-discount.php';
$path = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH);
$method = $_SERVER['REQUEST_METHOD'] ?? '';
header('Cache-Control: no-store');

if ($path === '/api/events.php' && $method === 'GET') {
    header('Content-Type: application/json; charset=utf-8');
    $events = [['id' => 'demo-event-0', 'name' => 'Болормаа доктор', 'startDate' => friend_discount_day(), 'endDate' => '']];
    foreach (range(1, 20) as $i) $events[] = ['id' => "demo-event-$i",
        'name' => "Туршилтын арга хэмжээ $i — кассын жижиг дэлгэц дээр бүтнээр харагдах урт нэр", 'startDate' => friend_discount_day(), 'endDate' => ''];
    echo json_encode(['ok' => true, 'events' => $events, 'membership' => ['eventId' => '', 'token' => 'demo-token']], JSON_THROW_ON_ERROR);
    return;
}
if ($path === '/api/friend-discount-history.php' && $method === 'GET') {
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode(['ok' => true, 'hasMore' => false, 'visits' => [['date' => friend_discount_day(), 'salon' => 'Хан-Уул салбар', 'people' => [
        ['name' => 'Жишээ А', 'title' => 'Туршилтын нэг удаагийн үйлчилгээ', 'discount' => 'Найзын хөнгөлөлт', 'percent' => 10, 'amount' => 10000],
        ['name' => 'Жишээ Б', 'title' => 'Туршилтын 4 оролттой курс', 'discount' => 'Найзын хөнгөлөлт', 'percent' => 10, 'amount' => 50000],
        ['name' => 'Жишээ В', 'title' => 'Туршилтын аяны курс', 'discount' => 'Жишээ аян', 'percent' => 30, 'amount' => 150000],
    ]]]], JSON_THROW_ON_ERROR);
    return;
}

if ($path === '/api/friend-discount-local' && $method === 'POST') {
    header('Content-Type: application/json; charset=utf-8');
    try {
        if (($_SERVER['HTTP_X_REQUESTED_WITH'] ?? '') !== 'KhalgaiSalon') throw new DomainException('Локал хүсэлт буруу байна.');
        $body = json_decode(file_get_contents('php://input'), true, 512, JSON_THROW_ON_ERROR);
        $sections = $body['sections'];
        $request = $body['request'];
        $plan = friend_discount_plan($sections, $request, ['role' => 'admin'], friend_discount_day());
        if (!empty($body['applying'])) {
            if ($plan['token'] === '' || !hash_equals($plan['token'], (string)($request['token'] ?? ''))) {
                throw new DomainException('Тооцоог дахин шалгана уу.');
            }
            [$customers, $targets] = friend_discount_apply($sections['customers'], $plan);
            $ids = array_column($targets, 0);
            echo json_encode(['ok' => true, 'customers' => array_values(array_filter($customers,
                static fn($c) => in_array((string)$c['id'], $ids, true)))], JSON_THROW_ON_ERROR);
        } else {
            echo json_encode(['ok' => true, 'rows' => $plan['rows'], 'choices' => $plan['choices'], 'token' => $plan['token']], JSON_THROW_ON_ERROR);
        }
    } catch (Throwable $error) {
        http_response_code(422);
        echo json_encode(['ok' => false, 'message' => $error instanceof DomainException ? $error->getMessage() : 'Локал хүсэлтийг уншиж чадсангүй.']);
    }
    return;
}

if (($path === '/' || $path === '/friend-discount-demo') && $method === 'GET') {
    $day = friend_discount_day();
    $salon = 'Хан-Уул салбар';
    $one = 'Туршилтын нэг удаагийн үйлчилгээ';
    $course = 'Туршилтын 4 оролттой курс';
    $campaignCourse = 'Туршилтын аяны курс';
    $customers = [];
    foreach ([
        [1, 'Жишээ А', $one, 100000, 'single'],
        [2, 'Жишээ Б', $course, 500000, 'course'],
        [3, 'Жишээ В', $course, 500000, 'course'],
        [4, 'Жишээ Г', $one, 100000, 'single'],
        [5, 'Жишээ Д', $campaignCourse, 500000, 'course'],
        [6, 'Жишээ Е', $course, 500000, 'course'],
        [7, 'Жишээ Ё', $course, 500000, 'course'],
    ] as [$id, $name, $title, $price, $kind]) {
        $branch = $id === 7 ? 'Чингэлтэй салбар' : $salon;
        $phone = '0000000' . $id;
        $service = ['id' => "demo-friend-service-$id", 'kind' => $kind, 'title' => $title, 'service' => $title,
            'salon' => $branch, 'staff' => 'Туршилтын ажилтан', 'date' => $day, 'createdAt' => $day,
            'price' => $price, 'basePrice' => $price, 'balance' => $price, 'payments' => [], 'visits' => [],
            'visitsTotal' => $kind === 'course' ? 4 : 1];
        $customers[] = ['id' => $id, 'name' => $name, 'phone' => $phone, 'type' => 'Хэрэглэгч', 'salon' => $branch,
            'last' => $day, 'date' => $day, 'unpaid' => true, 'age' => 30, 'serviceHistory' => [$service]];
    }
    $fixture = ['prototypeDataResetVersion' => 2, 'customers' => $customers,
        'salons' => [['id' => 1, 'name' => $salon], ['id' => 2, 'name' => 'Чингэлтэй салбар']],
        'discounts' => [['id' => 'demo-campaign', 'name' => 'Жишээ аян', 'percent' => 30, 'startDate' => $day, 'endDate' => $day,
            'salons' => [$salon], 'services' => ["course:dc:$campaignCourse"], 'days' => []]]];
    $settings = ['data' => ['single' => [['name' => $one, 'code' => 'ds', 'price' => 100000]],
        'course' => [['name' => $course, 'code' => 'dp', 'price' => 500000], ['name' => $campaignCourse, 'code' => 'dc', 'price' => 500000]]]];
    header('Content-Type: text/html; charset=utf-8');
    $jsonFlags = JSON_THROW_ON_ERROR | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT;
    ?>
<!doctype html><html lang="mn"><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">
<title>Найзын хөнгөлөлт — локал туршилт</title>
<style>body{font:16px system-ui;margin:32px auto;padding:12px;max-width:680px}button,a{display:inline-block;margin:6px 10px 6px 0;padding:8px}code{white-space:nowrap}</style>
<h1>Найзын хөнгөлөлт</h1>
<p>Зөвхөн зохиомол бүртгэлтэй локал туршилт. Сонголт дарахад энэ портын туршилтын өгөгдөл анхны төлөвт орно.</p>
<p><button data-demo="1">10% · А хувилбар</button> Жишээ А дээр <code>00000002</code>, <code>00000003</code> оруулна.</p>
<p><button data-demo="4">Зарласан 30% · Б хувилбар</button> Жишээ Г дээр <code>00000005</code>, <code>00000006</code> оруулна.</p>
<p><code>00000007</code> нь өөр салбартай жишээ. <a href="/index.html">Одоогийн туршилтаа үргэлжлүүлэх</a></p>
<script>
const localFixture = <?= json_encode($fixture, $jsonFlags) ?>;
const localSettings = <?= json_encode($settings, $jsonFlags) ?>;
document.querySelectorAll("[data-demo]").forEach(button => button.addEventListener("click", () => {
  const key = "khalgai_salon_local_mvp_v1";
  localStorage.setItem(key + ":data-source", "live-import");
  localStorage.setItem(key + ":service-settings", JSON.stringify(localSettings));
  localStorage.setItem(key, JSON.stringify(localFixture));
  sessionStorage.setItem("khalgai_salon_active_view_v1", "profile");
  sessionStorage.setItem("khalgai_salon_active_customer_v1", button.dataset.demo);
  location.assign("/index.html");
}));
</script></html>
    <?php
    return;
}

if (in_array($method, ['GET', 'HEAD'], true) && in_array($path, [
    '/index.html', '/app.js', '/styles.css', '/form-fields.css', '/pwa-window.css', '/pwa.js', '/fliphtml5.js',
    '/diagnostics.js', '/sms-campaigns.js', '/events.js', '/version.json', '/manifest.webmanifest', '/favicon.ico',
], true)) return false;
if (in_array($method, ['GET', 'HEAD'], true) && preg_match('~^/assets/(?:[a-zA-Z0-9_-]+/)*[a-zA-Z0-9_.-]+\.(?:png|webp|svg|jpg|jpeg|woff2?|ico)$~D', (string)$path)) return false;
http_response_code(404);

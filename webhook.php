<?php
declare(strict_types=1);

/**
 * LINE OA Webhook (XAMPP / PHP)
 * - เมนูสินค้า + เลือกแพ็กเกจด้วยปุ่ม (ส่งรหัสอัตโนมัติ) หรือพิมพ์รหัสเอง
 * - สรุปรายการ + ช่องทางชำระเงิน + QR PromptPay (ตามยอด)
 * - ส่งข้อความ “พิมพ์ เมนู …” แค่ครั้งเดียวต่อ user (ครั้งแรกที่ทัก / หรือ follow)
 *
 * ไฟล์นี้วางที่: C:\xampp\htdocs\linebot\webhook.php
 */

date_default_timezone_set('Asia/Bangkok');

/* =========================
   1) CONFIG (ต้องใส่ให้ถูก)
   ========================= */
const CHANNEL_SECRET = 'e199ef9743b63f115ec71b13cac7d26d';
const CHANNEL_ACCESS_TOKEN = 'SRQz95cEbsqIl3P+n8/IOOpKAIpZ9E59+wmq02WJ1rXaX4ddDlmNr6b/ip7FbjwE9wJn/EC69WqYiqhSKghNxNY8GMSdE0byZBf3ITivOIpvkutARvarNawOdx6LyQyTRhxhWu0n/zmk9s9lo6zmHgdB04t89/1O/w1cDnyilFU=';

// พร้อมเพย์ (เบอร์) สำหรับสร้าง QR
const PROMPTPAY_PHONE = '0828129100';

// ข้อความหลังลูกค้าส่งสลิป/รูป
const CONFIRM_TEXT = "เเจ้งเตื่อนสริปโอนเงินระบบทำรายการสำเร็จเเล้ว\nโปรดรอเจ้าที่ ส่งสินค้าให้ท่าน\nอาจะใช้เวลาสักครู่\n(เวลาทำการส่งของ 11.00-00.00น)";

// ช่องทางการชำระเงิน
const BANK_TEXT = "ช่องทางการชำระเงิน\n1231634823 กสิกรไทย\n5340706621 กรุงไทย\n0980514018 วอเลต\nชื่อบัญชี ธีรติกรณ์ ชุนรัตน";

// เปิด/ปิดตรวจ signature (ตอนดีบักตั้งเป็น false ได้)
const VERIFY_SIGNATURE = true;

/* =========================
   2) UTIL
   ========================= */
function log_debug(string $msg): void {
  $file = __DIR__ . '/debug.log';
  $line = '[' . date('Y-m-d H:i:s') . '] ' . $msg . PHP_EOL;
  @file_put_contents($file, $line, FILE_APPEND);
}

function json_response(int $code, array $payload): void {
  http_response_code($code);
  header('Content-Type: application/json; charset=utf-8');
  echo json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
  exit;
}

function line_reply(string $replyToken, array $messages): void {
  $url = 'https://api.line.me/v2/bot/message/reply';
  $body = json_encode([
    'replyToken' => $replyToken,
    'messages'   => $messages,
  ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

  $ch = curl_init($url);
  curl_setopt_array($ch, [
    CURLOPT_POST => true,
    CURLOPT_RETURNTRANSFER => true,
    CURLOPT_HTTPHEADER => [
      'Content-Type: application/json',
      'Authorization: Bearer ' . CHANNEL_ACCESS_TOKEN,
    ],
    CURLOPT_POSTFIELDS => $body,
    CURLOPT_TIMEOUT => 8,
  ]);

  $resp = curl_exec($ch);
  $errno = curl_errno($ch);
  $err = curl_error($ch);
  $http = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
  curl_close($ch);

  if ($errno !== 0 || $http >= 300) {
    log_debug("LINE reply failed http={$http} errno={$errno} err={$err} resp={$resp}");
  } else {
    log_debug("LINE reply ok http={$http}");
  }
}

/* =========================
   3) WELCOME ONCE (กันส่งซ้ำ)
   ========================= */
function welcome_store_path(): string {
  $dir = __DIR__ . '/data';
  if (!is_dir($dir)) @mkdir($dir, 0777, true);
  return $dir . '/welcome_sent.json';
}

function welcome_has_sent(string $userId): bool {
  $path = welcome_store_path();
  if (!is_file($path)) return false;
  $raw = @file_get_contents($path);
  if (!$raw) return false;
  $data = json_decode($raw, true);
  if (!is_array($data)) return false;
  return isset($data[$userId]);
}

function welcome_mark_sent(string $userId): void {
  $path = welcome_store_path();
  $data = [];
  if (is_file($path)) {
    $raw = @file_get_contents($path);
    $j = json_decode((string)$raw, true);
    if (is_array($j)) $data = $j;
  }
  $data[$userId] = time();
  @file_put_contents($path, json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), LOCK_EX);
}

/* =========================
   4) PromptPay QR (EMV TLV + CRC16)
   ========================= */
function pp_crc16(string $data): string {
  // CRC-16/CCITT-FALSE (poly 0x1021, init 0xFFFF)
  $crc = 0xFFFF;
  $len = strlen($data);
  for ($i = 0; $i < $len; $i++) {
    $crc ^= (ord($data[$i]) << 8);
    for ($b = 0; $b < 8; $b++) {
      $crc = ($crc & 0x8000) ? (($crc << 1) ^ 0x1021) : ($crc << 1);
      $crc &= 0xFFFF;
    }
  }
  return strtoupper(str_pad(dechex($crc), 4, '0', STR_PAD_LEFT));
}

function tlv(string $id, string $value): string {
  $len = strlen($value);
  return $id . str_pad((string)$len, 2, '0', STR_PAD_LEFT) . $value;
}

function pp_phone_0066(string $phone): string {
  $p = preg_replace('/\D+/', '', $phone);
  if ($p === null) $p = '';
  if (str_starts_with($p, '0')) $p = substr($p, 1);     // 082... -> 82...
  if (!str_starts_with($p, '66')) $p = '66' . $p;        // -> 6682...
  if (!str_starts_with($p, '0066')) $p = '00' . $p;      // -> 006682...
  return $p;
}

function promptpay_payload_phone_amount(string $phone, float $amount): string {
  $amt = number_format($amount, 2, '.', '');
  $pp = pp_phone_0066($phone);

  // Merchant Account Information (PromptPay): ID 29
  $merchantInfo = tlv('00', 'A000000677010111') . tlv('01', $pp);

  $payload =
    tlv('00', '01') .              // Payload Format Indicator
    tlv('01', '12') .              // Point of Initiation Method (12 = dynamic)
    tlv('29', $merchantInfo) .     // PromptPay
    tlv('52', '0000') .            // Merchant Category Code
    tlv('53', '764') .             // THB
    tlv('54', $amt) .              // Amount
    tlv('58', 'TH') .              // Country
    tlv('59', 'THIRATIKORN') .     // Merchant Name (ปรับได้)
    tlv('60', 'BANGKOK');          // City (ปรับได้)

  // CRC (63)
  $payloadNoCrc = $payload . '6304';
  $crc = pp_crc16($payloadNoCrc);
  return $payloadNoCrc . $crc;
}

function promptpay_qr_url(float $amount): string {
  $payload = promptpay_payload_phone_amount(PROMPTPAY_PHONE, $amount);
  // สร้าง QR ด้วย QuickChart (ภาพชัด สแกนง่าย) -> ปรับ size ได้
  return 'https://quickchart.io/qr?text=' . rawurlencode($payload) . '&size=700';
}

/* =========================
   5) CATALOG (สินค้า/รหัส)
   ========================= */
function catalog(): array {
  return [
    'NETFLIX' => [
      'title' => 'NETFLIX',
      'subtitle' => "ราคา Netflix 4K จอส่วนตัว\n(แอคหาร5 พร้อมกันได้4)",
      'image' => 'https://platform.theverge.com/wp-content/uploads/sites/2/chorus/uploads/chorus_asset/file/15844974/netflixlogo.0.0.1466448626.png?quality=90&strip=all&crop=1.2535702951444%2C0%2C97.492859409711%2C100&w=2400',
      'groups' => [
        [
          'name' => 'มือถือ iPad คอม🍁',
          'items' => [
            ['code' => 'NF1', 'label' => '7วัน 39฿',  'price' => 39],
            ['code' => 'NF2', 'label' => '30วัน 110฿', 'price' => 110],
          ],
        ],
        [
          'name' => 'ทีวีและอุปกรณ์ต่างๆ',
          'items' => [
            ['code' => 'NF3', 'label' => '7วัน 55฿',  'price' => 55],
            ['code' => 'NF4', 'label' => '30วัน 170฿', 'price' => 170],
          ],
        ],
        [
          'name' => 'จอเสริมส่วนตัวไม่ชนไม่หารกับใคร',
          'items' => [
            ['code' => 'NF5', 'label' => '7วัน 89฿',  'price' => 89],
            ['code' => 'NF6', 'label' => '30วัน 199฿', 'price' => 199],
          ],
        ],
      ],
    ],

    'IQIYI' => [
      'title' => 'IQIYI',
      'subtitle' => 'ราคา IQIYI🥑🥑',
      'image' => 'https://images-eds-ssl.xboxlive.com/image?url=4rt9.lXDC4H_93laV1_eHHFT949fUipzkiFOBH3fAiZZUCdYojwUyX2aTonS1aIwMrx6NUIsHfUHSLzjGJFxxtKW9JBQRXmiF9WwKoKZOyNbW1zhs1E97.OjVVvkkLXDMh9DjA2zTL7C9CrVFcZA61gJTRQOpqe8QQ4mpHEJCPU-&format=source',
      'groups' => [
        [
          'name' => 'แพ็กเกจ',
          'items' => [
            ['code' => 'IQ1', 'label' => '30วัน 49฿ ชน',   'price' => 49],
            ['code' => 'IQ2', 'label' => '30วัน 79฿ ไม่ชน', 'price' => 79],
            ['code' => 'IQ3', 'label' => '30วัน 110฿ ยกแอค', 'price' => 110],
          ],
        ],
      ],
    ],

    'DISNEY' => [
      'title' => 'Disney+🍒🍒',
      'subtitle' => 'รับเคลมกดใหม่ฟรีหากหลุดต้องมีหลักฐาน',
      'image' => 'https://storage.googleapis.com/techsauce-prod/uploads/2018/11/Disney-Logo-700x464.jpg',
      'groups' => [
        [
          'name' => 'ราคา Disney+ 1 วัน',
          'items' => [
            ['code' => 'DS1', 'label' => '1วัน 39฿ ไม่ชน', 'price' => 39],
          ],
        ],
        [
          'name' => 'ราคา Disney+ 7 วัน',
          'items' => [
            ['code' => 'DS2', 'label' => '7วัน 69฿ จอชน', 'price' => 69],
            ['code' => 'DS3', 'label' => '7วัน 79฿ ไม่ชน', 'price' => 79],
          ],
        ],
        [
          'name' => 'ราคา Disney+ 30 วัน',
          'items' => [
            ['code' => 'DS4', 'label' => '30วัน 149฿ ไม่ชน', 'price' => 149],
            ['code' => 'DS5', 'label' => '30วัน 139฿ จอชน', 'price' => 139],
          ],
        ],
      ],
    ],

    'WETV' => [
      'title' => 'WETV🍇',
      'subtitle' => 'ราคา WETV🍇',
      'image' => 'https://s.isanook.com/hi/0/ud/317/1589347/file.jpg',
      'groups' => [
        [
          'name' => 'แพ็กเกจ',
          'items' => [
            ['code' => 'WE1', 'label' => '30วัน 49฿ ชน', 'price' => 49],
            ['code' => 'WE2', 'label' => '30วัน 79฿ ไม่ชน', 'price' => 79],
            ['code' => 'WE3', 'label' => '30วัน 120฿ ยกแอค', 'price' => 120],
            ['code' => 'WE4', 'label' => '90วัน 99฿ หาร4ชน', 'price' => 99],
          ],
        ],
      ],
    ],

    'HBOMAX' => [
      'title' => 'HBO MAX 🥦',
      'subtitle' => 'เลือกความชัดได้',
      'image' => 'https://www.thumbsup.in.th/wp-content/uploads/2022/01/262427743_1364470070705092_4038507446999668489_n.png',
      'groups' => [
        [
          'name' => 'FULL HD🍍',
          'items' => [
            ['code' => 'HB1', 'label' => '30วัน 79฿ จอชน', 'price' => 79],
            ['code' => 'HB2', 'label' => '30วัน 99฿ ไม่ชน', 'price' => 99],
          ],
        ],
        [
          'name' => '4K',
          'items' => [
            ['code' => 'HB3', 'label' => '30วัน 129฿ จอชน', 'price' => 129],
            ['code' => 'HB4', 'label' => '30วัน 139฿ ไม่ชน', 'price' => 139],
          ],
        ],
      ],
    ],
  ];
}

function find_by_code(string $code): ?array {
  $code = strtoupper(trim($code));
  foreach (catalog() as $productKey => $p) {
    foreach ($p['groups'] as $g) {
      foreach ($g['items'] as $item) {
        if ($item['code'] === $code) {
          return [
            'productKey' => $productKey,
            'productTitle' => $p['title'],
            'groupName' => $g['name'],
            'item' => $item,
            'note' => $p['subtitle'] ?? '',
          ];
        }
      }
    }
  }
  return null;
}

/* =========================
   6) FLEX BUILDERS
   ========================= */
function flex_main_menu(): array {
  $cats = catalog();
  $buttons = [];
  foreach ($cats as $key => $p) {
    $buttons[] = [
      'type' => 'button',
      'style' => 'primary',
      'height' => 'sm',
      'action' => ['type' => 'message', 'label' => $p['title'], 'text' => $key],
    ];
  }
  $buttons[] = [
    'type' => 'button',
    'style' => 'secondary',
    'height' => 'sm',
    'action' => ['type' => 'message', 'label' => 'สินค้าอื่นๆ', 'text' => 'สินค้าอื่น'],
  ];

  return [
    'type' => 'bubble',
    'hero' => [
      'type' => 'image',
      'url' => 'https://zeroth-bronze-le9xjnni1y.edgeone.app/W8efnuvhJIiq85FTEW9qb-3CpBKDRyZHdflKnc0e8OW0TomUZmTHrOgsDDRf4LULxFBN0QByXfT68gvNrQ45ugnpn7aLhnG24okrREelbMXfTKnnrHmtD7y8AB4IzQWykCPUNF5rJUTpUxwFl42Qjw==.jpg',
      'size' => 'full',
      'aspectRatio' => '16:9',
      'aspectMode' => 'cover',
    ],
    'body' => [
      'type' => 'box',
      'layout' => 'vertical',
      'spacing' => 'md',
      'contents' => array_merge([
        ['type' => 'text', 'text' => 'เมนูสินค้า', 'weight' => 'bold', 'size' => 'xl'],
        ['type' => 'text', 'text' => 'กดเลือกหมวด หรือพิมพ์รหัสสินค้า (เช่น NF1, DS4)', 'size' => 'sm', 'wrap' => true, 'color' => '#666666'],
      ], $buttons),
    ],
  ];
}

function flex_product(string $productKey): ?array {
  $cats = catalog();
  if (!isset($cats[$productKey])) return null;
  $p = $cats[$productKey];

  $bubbles = [];
  foreach ($p['groups'] as $g) {
    $contents = [
      ['type' => 'text', 'text' => $p['title'], 'weight' => 'bold', 'size' => 'lg'],
      ['type' => 'text', 'text' => $g['name'], 'size' => 'sm', 'wrap' => true, 'color' => '#666666'],
      ['type' => 'separator', 'margin' => 'md'],
    ];

    foreach ($g['items'] as $it) {
      $label = $it['code'] . ' ' . $it['label'];
      if (mb_strlen($label) > 20) $label = $it['code'] . ' เลือกแพ็ก';
      $contents[] = [
        'type' => 'button',
        'style' => 'primary',
        'height' => 'sm',
        'action' => ['type' => 'message', 'label' => $label, 'text' => $it['code']],
      ];
    }

    $bubbles[] = [
      'type' => 'bubble',
      'hero' => [
        'type' => 'image',
        'url' => $p['image'],
        'size' => 'full',
        'aspectRatio' => '16:9',
        'aspectMode' => 'cover',
      ],
      'body' => [
        'type' => 'box',
        'layout' => 'vertical',
        'spacing' => 'md',
        'contents' => $contents,
      ],
      'footer' => [
        'type' => 'box',
        'layout' => 'vertical',
        'spacing' => 'sm',
        'contents' => [
          ['type' => 'text', 'text' => 'หรือพิมพ์รหัสเองได้เลย', 'size' => 'xs', 'color' => '#999999', 'wrap' => true],
        ],
      ],
    ];
  }

  return [
    'type' => 'carousel',
    'contents' => $bubbles,
  ];
}

function flex_order_summary(array $found): array {
  $title = $found['productTitle'];
  $group = $found['groupName'];
  $label = $found['item']['label'];
  $price = (int)$found['item']['price'];

  $qr = promptpay_qr_url((float)$price);

  $text =
    "สรุปรายการสั่งซื้อ\n" .
    "{$title} / {$group} / {$label}\n" .
    "ยอดชำระ: {$price}฿\n\n" .
    BANK_TEXT . "\n\n" .
    "PromptPay QR (ยอด {$price}฿) ส่งให้ด้านล่างนะคะ\n" .
    "โอนแล้วเเจ้งสลิปมาได้เลยนะคะ ขอบคุณค่ะ";

  return [
    'text' => $text,
    'qrUrl' => $qr,
    'price' => $price,
  ];
}

/* =========================
   7) WEBHOOK ENTRY
   ========================= */

// ทดสอบด้วยเบราว์เซอร์ (GET) ให้ขึ้น OK เฉยๆ
if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
  header('Content-Type: text/plain; charset=utf-8');
  echo 'OK';
  exit;
}

$body = file_get_contents('php://input') ?: '';
$signature = $_SERVER['HTTP_X_LINE_SIGNATURE'] ?? '';

if (VERIFY_SIGNATURE) {
  if ($signature === '') {
    http_response_code(400);
    echo 'Missing signature';
    exit;
  }
  $hash = base64_encode(hash_hmac('sha256', $body, CHANNEL_SECRET, true));
  if (!hash_equals($hash, $signature)) {
    http_response_code(400);
    echo 'Bad signature';
    exit;
  }
}

$data = json_decode($body, true);
$events = $data['events'] ?? [];
if (!is_array($events) || count($events) === 0) {
  echo 'OK';
  exit;
}

foreach ($events as $event) {
  $type = $event['type'] ?? '';
  $sourceType = $event['source']['type'] ?? '';
  $userId = $event['source']['userId'] ?? '';

  // 1) ตอนเพิ่มเพื่อน (follow) -> ส่งข้อความครั้งเดียว
  if ($type === 'follow' && $userId !== '') {
    if (!welcome_has_sent($userId)) {
      welcome_mark_sent($userId);
      line_reply($event['replyToken'], [
        ['type' => 'text', 'text' => 'สวัสดีค่ะ 😊 พิมพ์ "เมนู" เพื่อดูรายการสินค้าได้เลยค่ะ'],
      ]);
    }
    continue;
  }

  // 2) ลูกค้าส่งรูป (สลิป) -> ตอบข้อความสำเร็จ
  if ($type === 'message') {
    $msgType = $event['message']['type'] ?? '';
    if ($msgType === 'image') {
      line_reply($event['replyToken'], [
        ['type' => 'text', 'text' => CONFIRM_TEXT],
      ]);
      continue;
    }
  }

  // 3) ข้อความทั่วไป
  if ($type !== 'message') continue;
  if (($event['message']['type'] ?? '') !== 'text') continue;

  $replyToken = $event['replyToken'] ?? '';
  $textIn = trim((string)($event['message']['text'] ?? ''));
  if ($replyToken === '' || $textIn === '') continue;

  $textUpper = strtoupper($textIn);

  // ส่งข้อความแนะนำแค่ "ครั้งแรกที่ทัก" (ถ้ายังไม่เคย)
  if ($userId !== '' && !welcome_has_sent($userId)) {
    welcome_mark_sent($userId);
    line_reply($replyToken, [
      ['type' => 'text', 'text' => 'สวัสดีค่ะ 😊 พิมพ์ "เมนู" เพื่อดูรายการสินค้าได้เลยค่ะ'],
    ]);
    continue;
  }

  // A) เมนูหลัก
  if ($textIn === 'เมนู' || $textUpper === 'MENU') {
    line_reply($replyToken, [
      ['type' => 'flex', 'altText' => 'เมนูสินค้า', 'contents' => flex_main_menu()],
    ]);
    continue;
  }

  // B) เลือกหมวด (NETFLIX / IQIYI / DISNEY / WETV / HBOMAX)
  $cats = catalog();
  if (isset($cats[$textUpper])) {
    $flex = flex_product($textUpper);
    if ($flex) {
      line_reply($replyToken, [
        ['type' => 'flex', 'altText' => 'รายการแพ็กเกจ', 'contents' => $flex],
      ]);
    }
    continue;
  }

  // C) สินค้าอื่น
  if ($textIn === 'สินค้าอื่น' || $textIn === 'อื่นๆ' || $textUpper === 'OTHER') {
    line_reply($replyToken, [
      ['type' => 'text', 'text' => "หากต้องการสินค้าอื่น ๆ พิมพ์แจ้งแอดมินได้เลยนะคะ 🙏"],
    ]);
    continue;
  }

  // D) พิมพ์รหัส (NF1, DS4, ...)
  $found = find_by_code($textUpper);
  if ($found) {
    $sum = flex_order_summary($found);

    // ส่งสรุป + ส่งรูป QR (ถ้าอยากเอา QR ออก ให้คอมเมนต์ส่วน image ด้านล่าง)
    line_reply($replyToken, [
      ['type' => 'text', 'text' => $sum['text']],
      ['type' => 'image', 'originalContentUrl' => $sum['qrUrl'], 'previewImageUrl' => $sum['qrUrl']],
    ]);
    continue;
  }

  // E) ถ้าพิมพ์ว่ามีสลิป/โอนแล้ว (เป็นข้อความ) -> ตอบข้อความสำเร็จ
  if (mb_stripos($textIn, 'สลิป') !== false || mb_stripos($textIn, 'โอน') !== false) {
    line_reply($replyToken, [
      ['type' => 'text', 'text' => CONFIRM_TEXT],
    ]);
    continue;
  }

  // ไม่เข้าใจ -> ไม่ส่งซ้ำๆ (กันสแปม)
  // ถ้าต้องการให้ตอบกลับ ให้ปลดคอมเมนต์ด้านล่าง
  // line_reply($replyToken, [['type' => 'text', 'text' => 'พิมพ์ "เมนู" เพื่อดูรายการสินค้า หรือพิมพ์รหัส (เช่น NF1) ได้เลยค่ะ']]);
}

echo 'OK';

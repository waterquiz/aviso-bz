<?php
/**
 * Pure Earn - Aviso.bz YouTube Auto-Watch Bot
 * Target: https://aviso.bz/tasks-youtube
 * Features:
 *  - Interactive Menu (Start Work, Update Cookie & User-Agent, Check Account)
 *  - Auto-detection of Session Expiry / Login Redirect / Cloudflare Block
 *  - Live cookie cleaning (supports raw Cookie header & Cookie-Editor JSON)
 *  - Automatic interval telemetry (intervalView.php)
 *  - Task creation & exact signed timer verification (create-task-view.php)
 *  - Reward verification (ajax-youtube-external.php)
 *  - Railway / Cloud ENV auto-start support (AVISO_COOKIE)
 */

error_reporting(E_ALL & ~E_DEPRECATED);
date_default_timezone_set('UTC');

class AvisoYoutubeBot {
    private string $configFile;
    private array $config = [];
    private static bool $stopLoop = false;
    private ?string $caFile = null;
    private bool $envMode = false;
    private float $waitMinutes = 1.0;

    private const DEFAULT_UA = 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0.0.0 Safari/537.36';

    public function __construct(string $configFile = __DIR__ . '/aviso_config.json') {
        $this->configFile = $configFile;
        $this->detectCaFile();
        if (function_exists('sapi_windows_set_ctrl_handler')) {
            sapi_windows_set_ctrl_handler(function ($event) {
                if ($event === CTRL_C_EVENT) {
                    echo "\n\033[33m[!] Stopping Aviso Bot gracefully...\033[0m\n";
                    self::$stopLoop = true;
                }
            });
        }
    }

    private function detectCaFile(): void {
        $candidates = [
            'C:\\Program Files\\Git\\mingw64\\ssl\\certs\\ca-bundle.crt',
            'C:\\Program Files\\Git\\usr\\ssl\\certs\\ca-bundle.crt',
            'C:\\tools\\php\\extras\\ssl\\cacert.pem',
            'C:\\php\\extras\\ssl\\cacert.pem',
            '/etc/ssl/certs/ca-certificates.crt',
            '/etc/pki/tls/certs/ca-bundle.crt'
        ];
        foreach ($candidates as $c) {
            if (file_exists($c)) {
                $this->caFile = $c;
                break;
            }
        }
    }

    public static function clearScreen(): void {
        echo (stripos(PHP_OS, 'WIN') === 0) ? "\033[2J\033[H" : "\033[2J\033[;H";
    }

    public static function printBanner(string $subtitle = 'AVISO.BZ YOUTUBE AUTO-WATCH BOT'): void {
        echo "\033[36m" . str_repeat('=', 68) . "\033[0m\n";
        echo "\033[92m       ___  _   _ ____  _____   _____    _    ____  _   _ \033[0m\n";
        echo "\033[92m      / _ \\| | | |  _ \\| ____| | ____|  / \\  |  _ \\| \\ | |\033[0m\n";
        echo "\033[92m     | | | | | | | |_) |  _|   |  _|   / _ \\ | |_) |  \\| |\033[0m\n";
        echo "\033[92m     | |_| | |_| |  _ <| |___  | |___ / ___ \\|  _ <| |\\  |\033[0m\n";
        echo "\033[92m      \\___/ \\___/|_| \\_\\_____| |_____/_/   \\_\\_| \\_\\_| \\_|\033[0m\n";
        echo "\033[33m" . str_pad($subtitle, 68, ' ', STR_PAD_BOTH) . "\033[0m\n";
        echo "\033[36m" . str_repeat('=', 68) . "\033[0m\n\n";
    }

    public static function cleanCookies(string $raw): string {
        $raw = trim($raw);
        if (empty($raw)) return '';

        // Strip leading "Cookie:" header label if copied from DevTools
        $raw = preg_replace('/^cookie\s*:\s*/i', '', $raw);

        // Strip wrapping quotes if entire string is quoted
        if ((str_starts_with($raw, '"') && str_ends_with($raw, '"')) ||
            (str_starts_with($raw, "'") && str_ends_with($raw, "'"))) {
            $raw = substr($raw, 1, -1);
        }

        // Handle Cookie-Editor JSON array export: [{"name":"PHPSESSID","value":"..."}, ...]
        if (str_starts_with($raw, '[')) {
            $jsonArr = json_decode($raw, true);
            if (is_array($jsonArr)) {
                $pairs = [];
                foreach ($jsonArr as $item) {
                    if (!empty($item['name']) && isset($item['value'])) {
                        $pairs[] = trim($item['name']) . '=' . trim((string)$item['value']);
                    }
                }
                if (!empty($pairs)) {
                    return implode('; ', $pairs);
                }
            }
        }

        $ignored = ['expires', 'path', 'domain', 'max-age', 'secure', 'httponly', 'samesite'];
        $parts = explode(';', $raw);
        $cleanMap = [];
        foreach ($parts as $p) {
            $p = trim($p);
            if (empty($p) || strpos($p, '=') === false) continue;
            list($k, $v) = explode('=', $p, 2);
            $k = trim($k);
            $v = trim($v);
            if (empty($k) || in_array(strtolower($k), $ignored, true)) continue;
            $cleanMap[$k] = $v;
        }

        $clean = [];
        foreach ($cleanMap as $k => $v) {
            $clean[] = $k . '=' . $v;
        }
        return implode('; ', $clean);
    }

    private function getEnvVar(array $names): string {
        foreach ($names as $name) {
            $val = getenv($name);
            if ($val !== false && $val !== '') return (string)$val;
            if (!empty($_ENV[$name])) return (string)$_ENV[$name];
            if (!empty($_SERVER[$name])) return (string)$_SERVER[$name];
        }
        return '';
    }

    public function loadConfig(bool $allowPrompt = false): bool {
        // 1. Support Railway / Cloud Environment Variables
        $envCookie = $this->getEnvVar(['AVISO_COOKIE', 'COOKIE']);
        $envUA     = $this->getEnvVar(['AVISO_USER_AGENT', 'USER_AGENT']);
        $envWait   = $this->getEnvVar(['AVISO_WAIT_MINUTES', 'WAIT_MINUTES']);
        $envUser   = $this->getEnvVar(['AVISO_USERNAME']);
        $envUid    = $this->getEnvVar(['AVISO_USER_ID']);

        if ($envWait !== '' && is_numeric($envWait) && (float)$envWait > 0) {
            $this->waitMinutes = (float)$envWait;
        }
        if ($envCookie !== '') {
            $this->envMode = true;
            $this->config['accounts'] = [[
                'username'   => $envUser !== '' ? $envUser : 'aviso_user',
                'user_id'    => $envUid,
                'cookie'     => self::cleanCookies($envCookie),
                'user_agent' => $envUA !== '' ? $envUA : self::DEFAULT_UA
            ]];
            return true;
        }

        // 2. Load from local config file
        if (!file_exists($this->configFile)) {
            if ($allowPrompt) {
                $this->createDefaultConfig();
            } else {
                $this->config = ['accounts' => []];
                return true;
            }
        }
        $raw = file_get_contents($this->configFile);
        $raw = trim((string)$raw, "\xEF\xBB\xBF");
        $this->config = json_decode($raw, true) ?: ['accounts' => []];
        if (!isset($this->config['accounts']) || !is_array($this->config['accounts'])) {
            $this->config['accounts'] = [];
        }
        if (isset($this->config['wait_minutes']) && is_numeric($this->config['wait_minutes']) && (float)$this->config['wait_minutes'] > 0) {
            $this->waitMinutes = (float)$this->config['wait_minutes'];
        }

        if (empty($this->config['accounts']) && $allowPrompt) {
            echo "\033[31m[!] No Aviso accounts configured in aviso_config.json\033[0m\n";
            $this->promptUpdateCookieAndUA();
            return !empty($this->config['accounts']);
        }
        return true;
    }

    private function saveConfig(): void {
        if ($this->envMode) return;
        file_put_contents($this->configFile, json_encode($this->config, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
    }

    private function createDefaultConfig(): void {
        $default = ['accounts' => []];
        file_put_contents($this->configFile, json_encode($default, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
    }

    public function promptUpdateCookieAndUA(): void {
        self::clearScreen();
        self::printBanner('UPDATE AVISO.BZ COOKIE & USER-AGENT');

        $current = $this->config['accounts'][0] ?? [];
        $curUser = $current['username'] ?? 'Not set';
        $curUid  = $current['user_id'] ?? 'N/A';
        $curUA   = $current['user_agent'] ?? self::DEFAULT_UA;
        $curCook = $current['cookie'] ?? '';

        echo "\033[36mHow to get fresh Cookie & User-Agent:\033[0m\n";
        echo "  1. Open \033[92mhttps://aviso.bz/tasks-youtube\033[0m in Chrome/Browser and log in.\n";
        echo "  2. Open DevTools (F12) -> Network -> reload -> click 'tasks-youtube'.\n";
        echo "  3. Copy Request Headers: \033[93mCookie\033[0m (with PHPSESSID=...) and \033[93mUser-Agent\033[0m.\n";
        echo str_repeat('-', 68) . "\n";
        echo "  Current Account   : \033[92m{$curUser}\033[0m (ID: {$curUid})\n";
        echo "  Current Cookie    : " . (!empty($curCook) ? substr($curCook, 0, 50) . '...' : "\033[31mEmpty\033[0m") . "\n";
        echo "  Current User-Agent: \033[90m{$curUA}\033[0m\n";
        echo str_repeat('-', 68) . "\n\n";

        echo "Paste NEW Cookie string (or press Enter to keep current):\n> ";
        $rawCookie = trim((string)fgets(STDIN));
        if (!empty($rawCookie)) {
            $cleaned = self::cleanCookies($rawCookie);
            if (empty($cleaned)) {
                echo "\033[31m[!] Invalid cookie format. Keeping previous cookie.\033[0m\n";
                $cleaned = $curCook;
            }
        } else {
            $cleaned = $curCook;
        }

        if (empty($cleaned)) {
            echo "\033[31m[!] Cookie cannot be empty.\033[0m\n";
            return;
        }

        if (stripos($cleaned, 'PHPSESSID=') === false) {
            echo "\033[33m[!] Warning: PHPSESSID was not found in your cookie string. Login may fail.\033[0m\n";
        }

        echo "\nPaste NEW User-Agent (or press Enter to keep current):\n> ";
        $newUA = trim((string)fgets(STDIN));
        if (empty($newUA)) {
            $newUA = $curUA;
        }
        $newUA = preg_replace('/^user-agent\s*:\s*/i', '', $newUA);

        $acc = [
            'username'   => $current['username'] ?? 'aviso_user',
            'user_id'    => $current['user_id'] ?? '',
            'cookie'     => $cleaned,
            'user_agent' => trim($newUA)
        ];

        echo "\n\033[36m[*] Testing new Cookie & User-Agent on aviso.bz...\033[0m\n";
        $status = $this->fetchTasksPage($acc);

        if ($status['logged_in']) {
            if (!empty($status['username'])) $acc['username'] = $status['username'];
            if (!empty($status['user_id']))  $acc['user_id']  = $status['user_id'];
            $this->config['accounts'][0] = $acc;
            $this->saveConfig();

            echo "\033[92m[✓] LOGIN VERIFIED & SAVED!\033[0m\n";
            echo "    User            : \033[92m{$acc['username']}\033[0m (ID: {$acc['user_id']})\n";
            echo "    Balance         : \033[93m{$status['balance']}\033[0m\n";
            echo "    Available Tasks : \033[92m" . count($status['tasks']) . "\033[0m\n";
        } else {
            $this->config['accounts'][0] = $acc;
            $this->saveConfig();
            echo "\033[31m[x] LOGIN FAILED: {$status['error']}\033[0m\n";
            echo "\033[33m    Tip: Make sure your Cookie & User-Agent come from the SAME active browser session.\033[0m\n";
        }
    }

    public function request(string $url, string $method = 'GET', $data = null, array &$acc = [], string $referer = 'https://aviso.bz/tasks-youtube', bool $isAjax = false): array {
        $ch = curl_init($url);
        $ua = !empty($acc['user_agent']) ? $acc['user_agent'] : self::DEFAULT_UA;

        $headers = [
            'User-Agent: ' . $ua,
            'Cookie: ' . self::cleanCookies($acc['cookie'] ?? ''),
            'Referer: ' . $referer,
            'Accept-Language: ru-RU,ru;q=0.9,en-US;q=0.8,en;q=0.7',
        ];

        if ($isAjax) {
            $headers[] = 'Accept: application/json, text/javascript, */*; q=0.01';
            $headers[] = 'X-Requested-With: XMLHttpRequest';
            $headers[] = 'Origin: https://aviso.bz';
        } else {
            $headers[] = 'Accept: text/html,application/xhtml+xml,application/xml;q=0.9,image/avif,image/webp,*/*;q=0.8';
            $headers[] = 'Upgrade-Insecure-Requests: 1';
        }

        $capturedSetCookies = [];

        $opts = [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_ENCODING       => '',
            CURLOPT_HTTPHEADER     => $headers,
            CURLOPT_SSL_VERIFYPEER => false,
            CURLOPT_SSL_VERIFYHOST => 0,
            CURLOPT_TIMEOUT        => 30,
            CURLOPT_HEADERFUNCTION => function ($chHandle, $headerLine) use (&$capturedSetCookies) {
                if (stripos($headerLine, 'Set-Cookie:') === 0) {
                    $cookieStr = trim(substr($headerLine, 11));
                    $cookiePart = explode(';', $cookieStr)[0];
                    if (strpos($cookiePart, '=') !== false) {
                        list($k, $v) = explode('=', $cookiePart, 2);
                        $k = trim($k);
                        $v = trim($v);
                        if ($k !== '' && $v !== '' && $v !== 'deleted') {
                            $capturedSetCookies[$k] = $v;
                        }
                    }
                }
                return strlen($headerLine);
            }
        ];

        if ($this->caFile) {
            $opts[CURLOPT_CAINFO] = $this->caFile;
        }

        if ($method === 'POST') {
            $opts[CURLOPT_POST] = true;
            $opts[CURLOPT_POSTFIELDS] = is_array($data) ? http_build_query($data) : $data;
        }

        curl_setopt_array($ch, $opts);
        $body = (string)curl_exec($ch);
        $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $effectiveUrl = (string)curl_getinfo($ch, CURLINFO_EFFECTIVE_URL);
        $curlErr = curl_error($ch);

        return [
            'code'          => $code,
            'body'          => $body,
            'effective_url' => $effectiveUrl,
            'error'         => $curlErr,
            'set_cookies'   => $capturedSetCookies
        ];
    }

    private function mergeSetCookies(array &$acc, array $setCookies): void {
        if (empty($setCookies) || empty($acc['cookie'])) return;
        $existing = [];
        foreach (explode(';', self::cleanCookies($acc['cookie'])) as $part) {
            $part = trim($part);
            if ($part === '' || strpos($part, '=') === false) continue;
            list($k, $v) = explode('=', $part, 2);
            $existing[trim($k)] = trim($v);
        }
        $changed = false;
        foreach ($setCookies as $k => $v) {
            if (($existing[$k] ?? null) !== $v) {
                $existing[$k] = $v;
                $changed = true;
            }
        }
        if ($changed) {
            $rebuilt = [];
            foreach ($existing as $k => $v) {
                $rebuilt[] = $k . '=' . $v;
            }
            $acc['cookie'] = implode('; ', $rebuilt);
            if (!empty($this->config['accounts'][0])) {
                $this->config['accounts'][0]['cookie'] = $acc['cookie'];
                $this->saveConfig();
            }
        }
    }

    public function fetchTasksPage(array &$acc): array {
        $res = $this->request('https://aviso.bz/tasks-youtube', 'GET', null, $acc, 'https://aviso.bz/');
        $code = $res['code'];
        $html = $res['body'];
        $effUrl = $res['effective_url'];

        if ($code === 0 || !empty($res['error'])) {
            return [
                'logged_in' => false,
                'error'     => 'Network error: ' . ($res['error'] ?: 'Connection failed'),
                'html'      => '',
                'tasks'     => []
            ];
        }

        // Cloudflare challenge check
        if ($code === 403 || $code === 503 || stripos($html, 'Just a moment...') !== false || stripos($html, 'cf-challenge') !== false) {
            return [
                'logged_in' => false,
                'error'     => "Cloudflare challenge / blocked (HTTP {$code}). Update Cookie (with cf_clearance) & User-Agent.",
                'html'      => $html,
                'tasks'     => []
            ];
        }

        if ($code !== 200) {
            return [
                'logged_in' => false,
                'error'     => "Unexpected HTTP status {$code}",
                'html'      => $html,
                'tasks'     => []
            ];
        }

        // Login redirect / logged-out detection
        $hasLogout = (stripos($html, '/logout') !== false || stripos($html, 'Выход') !== false);
        $hasBalanceEl = (stripos($html, 'new-money-ballans') !== false || stripos($html, 'user-block-info-userid') !== false);
        $isLoginPage = (
            stripos($effUrl, '/login') !== false ||
            preg_match('/<title>\s*Aviso\s*-\s*Вход/iu', $html) ||
            (!$hasLogout && !$hasBalanceEl)
        );

        if ($isLoginPage) {
            return [
                'logged_in' => false,
                'error'     => 'Session expired or invalid cookie (Redirected to Aviso Login page).',
                'html'      => $html,
                'tasks'     => []
            ];
        }

        // Session is valid -> persist any refreshed Set-Cookie values
        if (!empty($res['set_cookies'])) {
            $this->mergeSetCookies($acc, $res['set_cookies']);
        }

        $username = $acc['username'] ?? '';
        if (preg_match('/id=["\']user-block-info-username["\'][^>]*>([^<]+)/i', $html, $um)) {
            $username = trim($um[1]);
        }

        $userId = $acc['user_id'] ?? '';
        if (preg_match('/id=["\']user-block-info-userid["\'][^>]*>(\d+)/i', $html, $uidm)) {
            $userId = trim($uidm[1]);
        } elseif (preg_match('/var\s+id_user\s*=\s*[\'"]?(\d+)[\'"]?/i', $html, $uidm2)) {
            $userId = trim($uidm2[1]);
        }

        $balance = 'N/A';
        if (preg_match('/<span[^>]*id=["\']new-money-ballans["\'][^>]*>([\s\S]*?)<\/span>/i', $html, $b)) {
            $balance = trim(preg_replace('/\s+/', ' ', strip_tags($b[1])));
        } elseif (preg_match('/id=["\']user-balance["\'][^>]*>([^<]+)/i', $html, $b2)) {
            $balance = trim($b2[1]);
        }

        $pageSid = '';
        if (preg_match('/var\s+sid\s*=\s*[\'"]([a-zA-Z0-9_-]+)[\'"]/i', $html, $sm)) {
            $pageSid = $sm[1];
        }

        // Identify hidden CSS honeypot / removed task IDs: <style>#ads-link-12345{display:none;}</style>
        $hiddenIds = [];
        if (preg_match_all('/#ads-link-(\d+)\s*\{\s*display\s*:\s*none/i', $html, $hm)) {
            $hiddenIds = array_flip($hm[1]);
        }

        // Parse real task tables
        $tasks = [];
        if (preg_match_all('/<table[^>]+id=["\']ads-link-(\d+)["\'][^>]*>([\s\S]*?)<\/table>/i', $html, $tblMatches, PREG_SET_ORDER)) {
            foreach ($tblMatches as $tm) {
                $tid = $tm[1];
                if (isset($hiddenIds[$tid])) continue;
                $tblHtml = $tm[2];

                $timer = 10;
                if (preg_match('/funcjs\[\'start_youtube_new\'\]\(\s*' . $tid . '\s*,\s*\'?(\d+)/i', $tblHtml, $tM1)) {
                    $timer = max(1, (int)$tM1[1]);
                } elseif (preg_match('/ads_timer_' . $tid . '[^>]+value=["\'](\d+)/i', $tblHtml, $tM2)) {
                    $timer = max(1, (int)$tM2[1]);
                }

                $cost = '0.020 руб.';
                if (preg_match('/title=["\']Стоимость просмотра["\'][^>]*>([0-9.,]+)/iu', $tblHtml, $cM)) {
                    $cost = trim($cM[1]) . ' руб.';
                } elseif (preg_match('/class=["\']cost-count-ajax["\'][^>]*>([^<]+)/i', $tblHtml, $cM2)) {
                    $cost = trim($cM2[1]);
                }

                $tasks[$tid] = [
                    'id'    => $tid,
                    'timer' => $timer,
                    'cost'  => $cost
                ];
            }
        }

        // Fallback if Aviso renders start_youtube_new outside <table id="ads-link-...">
        if (empty($tasks) && preg_match_all('/funcjs\[\'start_youtube_new\'\]\(\s*(\d+)\s*,\s*\'?(\d+)/i', $html, $fMatches, PREG_SET_ORDER)) {
            foreach ($fMatches as $fm) {
                $tid = $fm[1];
                if (isset($hiddenIds[$tid]) || isset($tasks[$tid])) continue;
                $tasks[$tid] = [
                    'id'    => $tid,
                    'timer' => max(1, (int)$fm[2]),
                    'cost'  => '0.020 руб.'
                ];
            }
        }

        return [
            'logged_in' => true,
            'username'  => $username,
            'user_id'   => $userId,
            'balance'   => $balance,
            'sid'       => $pageSid,
            'tasks'     => array_values($tasks),
            'html'      => $html,
            'error'     => ''
        ];
    }

    private function isInteractiveTty(): bool {
        if ($this->envMode) return false;
        if (function_exists('stream_isatty')) {
            return @stream_isatty(STDOUT);
        }
        if (function_exists('posix_isatty')) {
            return @posix_isatty(STDOUT);
        }
        return true;
    }

    public function countdown(int $seconds, string $taskMsg = 'Watching Video', bool $asMinutes = false): bool {
        if ($seconds <= 0) return true;
        $isTty = $this->isInteractiveTty();

        if (!$isTty) {
            if ($asMinutes || $seconds >= 60) {
                $mins = intdiv($seconds, 60);
                $secs = $seconds % 60;
                $timeStr = sprintf('%02dm %02ds', $mins, $secs);
            } else {
                $timeStr = sprintf('%ds', $seconds);
            }
            echo "   [{$taskMsg}] Waiting {$timeStr}...\n";
            @flush();
            for ($i = $seconds; $i > 0; $i--) {
                if (self::$stopLoop) return false;
                if ($i < $seconds && $i % 30 === 0) {
                    $m = intdiv($i, 60);
                    $s = $i % 60;
                    echo "   [{$taskMsg}] " . sprintf('%02dm %02ds', $m, $s) . " remaining...\n";
                    @flush();
                }
                sleep(1);
            }
            echo "   [{$taskMsg}] Done!\n";
            @flush();
            return true;
        }

        for ($i = $seconds; $i > 0; $i--) {
            if (self::$stopLoop) return false;
            $progress = (int)round((($seconds - $i) / $seconds) * 20);
            $bar = str_repeat('=', max(0, $progress)) . '>' . str_repeat(' ', max(0, 20 - $progress));
            if ($asMinutes || $i >= 60) {
                $mins = intdiv($i, 60);
                $secs = $i % 60;
                $timeStr = sprintf('%02dm %02ds', $mins, $secs);
            } else {
                $timeStr = sprintf('%2ds', $i);
            }
            printf("\r   \033[36m[%s]\033[0m [%-21s] \033[93m%s\033[0m remaining...   ", $taskMsg, $bar, $timeStr);
            flush();
            sleep(1);
        }
        printf("\r   \033[36m[%s]\033[0m [%-21s] \033[92mDone!\033[0m                        \n", $taskMsg, str_repeat('=', 21));
        return true;
    }

    private function promptWaitMinutes(): void {
        $defaultMin = $this->waitMinutes;
        echo "\nHow many \033[93mminutes\033[0m to wait when Available Tasks = 0? [default: {$defaultMin} min]: ";
        $input = trim((string)fgets(STDIN));
        if ($input !== '' && is_numeric($input) && (float)$input > 0) {
            $this->waitMinutes = (float)$input;
            $this->config['wait_minutes'] = $this->waitMinutes;
            $this->saveConfig();
        }
    }

    public function run(bool $autoStart = false): void {
        if (!$this->loadConfig(false)) {
            return;
        }

        $isStdinTty = function_exists('stream_isatty') ? @stream_isatty(STDIN) : true;

        // Cloud / Railway ENV mode, --auto flag, or non-interactive container skips interactive menu
        if ($this->envMode || $autoStart || (!$isStdinTty && empty($this->config['accounts']))) {
            if (empty($this->config['accounts'])) {
                echo "\033[33m[!] No AVISO_COOKIE found in environment variables or aviso_config.json.\033[0m\n";
                echo "\033[36m[i] On Railway: set AVISO_COOKIE and AVISO_USER_AGENT in service Variables.\033[0m\n";
                echo "\033[36m[i] Waiting 30s before rechecking...\033[0m\n";
                sleep(30);
                return;
            }
            $this->startWork();
            return;
        }

        // Interactive Menu
        while (true) {
            self::$stopLoop = false;
            self::clearScreen();
            self::printBanner('AVISO.BZ YOUTUBE AUTO-WATCH BOT');

            $acc = $this->config['accounts'][0] ?? null;
            $accLabel = $acc
                ? "\033[92m" . ($acc['username'] ?: 'Configured') . " (" . ($acc['user_id'] ?: 'N/A') . ")\033[0m"
                : "\033[31mNot Configured\033[0m";
            $cookieLabel = ($acc && !empty($acc['cookie']))
                ? (stripos($acc['cookie'], 'PHPSESSID=') !== false ? "\033[92mPresent\033[0m" : "\033[33mMissing PHPSESSID\033[0m")
                : "\033[31mMissing\033[0m";
            $uaPreview = ($acc && !empty($acc['user_agent']))
                ? substr($acc['user_agent'], 0, 48) . (strlen($acc['user_agent']) > 48 ? '...' : '')
                : 'Default Chrome';

            echo "\033[37m [Target Site] -> \033[92mhttps://aviso.bz/tasks-youtube\033[0m\n";
            echo "\033[37m [Account]     -> {$accLabel}\n";
            echo "\033[37m [Cookie]      -> {$cookieLabel}\n";
            echo "\033[37m [User-Agent]  -> \033[90m{$uaPreview}\033[0m\n";
            echo "\033[37m [Wait Time]   -> \033[93m{$this->waitMinutes} min\033[0m (when 0 tasks)\n";
            echo "\033[36m" . str_repeat('~', 68) . "\033[0m\n\n";

            echo "  \033[92m[1]\033[0m Start Work (Auto-Watch YouTube Tasks)\n";
            echo "  \033[92m[2]\033[0m Update Cookie & User-Agent\n";
            echo "  \033[92m[3]\033[0m Check Account Login & Balance\n";
            echo "  \033[31m[0]\033[0m Exit\n\n";
            echo "\033[36m" . str_repeat('~', 68) . "\033[0m\n";
            echo "Select option: ";

            $choice = trim((string)fgets(STDIN));

            if ($choice === '1') {
                if (empty($this->config['accounts'])) {
                    echo "\n\033[33m[!] Please add your Cookie & User-Agent first.\033[0m\n";
                    sleep(1);
                    $this->promptUpdateCookieAndUA();
                    if (!empty($this->config['accounts'])) {
                        $this->promptWaitMinutes();
                        $this->startWork();
                    }
                } else {
                    $this->promptWaitMinutes();
                    $this->startWork();
                }
                if (!$this->envMode) {
                    echo "\nPress Enter to return to Aviso menu...";
                    fgets(STDIN);
                }
            } elseif ($choice === '2') {
                $this->promptUpdateCookieAndUA();
                echo "\nPress Enter to return to Aviso menu...";
                fgets(STDIN);
            } elseif ($choice === '3') {
                $this->checkAccountStatus();
                echo "\nPress Enter to return to Aviso menu...";
                fgets(STDIN);
            } elseif ($choice === '0') {
                return;
            } else {
                echo "\033[31mInvalid option.\033[0m Press Enter...";
                fgets(STDIN);
            }
        }
    }

    public function checkAccountStatus(): void {
        self::clearScreen();
        self::printBanner('AVISO.BZ ACCOUNT STATUS CHECK');

        if (empty($this->config['accounts'])) {
            echo "\033[31m[!] No account configured. Choose option [2] Update Cookie & User-Agent.\033[0m\n";
            return;
        }

        $acc = &$this->config['accounts'][0];
        echo "\033[36m[*] Connecting to https://aviso.bz/tasks-youtube...\033[0m\n\n";
        $status = $this->fetchTasksPage($acc);

        if ($status['logged_in']) {
            if (!empty($status['username'])) $acc['username'] = $status['username'];
            if (!empty($status['user_id']))  $acc['user_id']  = $status['user_id'];
            $this->saveConfig();

            echo "\033[92m[✓] SESSION ACTIVE (LOGGED IN)\033[0m\n";
            echo "    Username        : \033[92m{$acc['username']}\033[0m\n";
            echo "    User ID         : \033[92m{$acc['user_id']}\033[0m\n";
            echo "    Balance         : \033[93m{$status['balance']}\033[0m\n";
            echo "    Available Tasks : \033[92m" . count($status['tasks']) . "\033[0m\n";
        } else {
            echo "\033[31m[x] SESSION EXPIRED / NOT LOGGED IN\033[0m\n";
            echo "    Reason: {$status['error']}\n";
            echo "\n\033[33m    -> Use Menu Option [2] to update your Cookie & User-Agent.\033[0m\n";
        }
    }

    public function startWork(): void {
        self::$stopLoop = false;
        self::clearScreen();
        self::printBanner();

        if (empty($this->config['accounts'])) {
            echo "\033[31m[!] No Aviso account configured.\033[0m\n";
            return;
        }

        foreach ($this->config['accounts'] as $accIdx => &$acc) {
            if (self::$stopLoop) break;
            echo "\033[37m [Target Site]    -> \033[92mhttps://aviso.bz/tasks-youtube\033[0m\n";
            echo "\033[37m [Account ID]     -> \033[92m" . ($acc['username'] ?? 'User') . " (" . ($acc['user_id'] ?? 'N/A') . ")\033[0m\n";
            echo "\033[37m [Wait On 0 Task] -> \033[93m{$this->waitMinutes} min\033[0m\n";
            echo "\033[36m" . str_repeat('-', 68) . "\033[0m\n";

            $this->processAccountTasks($acc);
        }

        echo "\n\033[92m[✓] Aviso YouTube worker stopped.\033[0m\n";
    }

    private function waitForNewTasks(string $reason): bool {
        $waitSec = max(1, (int)round($this->waitMinutes * 60));
        $waitLabel = ($this->waitMinutes == 1.0) ? '1 minute' : "{$this->waitMinutes} minutes";
        echo "   \033[33m[i] {$reason} Waiting {$waitLabel}...\033[0m\n";
        return $this->countdown($waitSec, 'Waiting for new tasks', true);
    }

    public function processAccountTasks(array &$acc): void {
        $consecutiveFails = 0;
        $consecutiveSkips = 0;

        while (!self::$stopLoop) {
            // Step A: Load tasks page & verify login
            $status = $this->fetchTasksPage($acc);

            if (!$status['logged_in']) {
                echo "\n\033[31m   [!] SESSION ERROR: {$status['error']}\033[0m\n";
                if ($this->envMode) {
                    echo "\033[33m   [!] Update AVISO_COOKIE in environment variables. Retrying in 60s...\033[0m\n";
                    if (!$this->countdown(60, 'Waiting for valid cookie')) break;
                    $this->loadConfig(false);
                    continue;
                } else {
                    echo "\033[33m   [i] Your cookie expired! Returning to menu so you can update Cookie & User-Agent.\033[0m\n";
                    return;
                }
            }

            if (!empty($status['username'])) $acc['username'] = $status['username'];
            if (!empty($status['user_id']))  $acc['user_id']  = $status['user_id'];
            $this->saveConfig();

            $balance    = $status['balance'];
            $pageSid    = $status['sid'];
            $taskList   = $status['tasks'];
            $totalFound = count($taskList);

            echo "   \033[92m[Aviso Info]\033[0m Balance: \033[93m{$balance}\033[0m | Available Tasks: \033[92m{$totalFound}\033[0m\n";

            if ($totalFound === 0) {
                $consecutiveSkips = 0;
                if (!$this->waitForNewTasks("Logged in as {$acc['username']}, but 0 YouTube tasks are left on Aviso right now.")) {
                    break;
                }
                continue;
            }

            $taskNum = 0;
            foreach ($taskList as $task) {
                if (self::$stopLoop) break;
                $taskNum++;
                $taskId = $task['id'];
                $timer  = $task['timer'];
                $cost   = $task['cost'];

                echo "\n   \033[94m[Task {$taskNum}/{$totalFound}]\033[0m ID: \033[37m#{$taskId}\033[0m | Reward: \033[92m{$cost}\033[0m | Watch: \033[93m{$timer}s\033[0m\n";

                // Step 1: Send Interval Telemetry
                $timestamp = round(microtime(true) * 1000);
                $telemetryData = [
                    'createIntervalView' => 'true',
                    'campaign_id'        => $taskId,
                    'type_work'          => 'youtube_view',
                    'view_ccx'           => rand(320, 680),
                    'view_ccy'           => rand(180, 420),
                    'view_pcx'           => rand(320, 680),
                    'view_pcy'           => rand(450, 850),
                    'view_it'            => 'true',
                    'time'               => $timestamp
                ];
                $this->request('https://aviso.bz/ajax/intervalView.php', 'POST', $telemetryData, $acc, 'https://aviso.bz/tasks-youtube', true);

                // Step 2: Create task view session
                $tabId = substr(str_shuffle('0123456789abcdefghijklmnopqrstuvwxyz'), 0, 25);
                $createUrl = "https://aviso.bz/go/create-task-view.php?id={$taskId}&show_popup_for_cookie=yes&tabId={$tabId}&show-notify=yes&yt_checked=1";
                $createRes = $this->request($createUrl, 'GET', null, $acc, 'https://aviso.bz/tasks-youtube');

                if ($createRes['code'] !== 200) {
                    echo "      \033[31m[x] Failed to initiate task view (HTTP {$createRes['code']})\033[0m\n";
                    $consecutiveFails++;
                    if ($consecutiveFails > 5) {
                        echo "\033[31m[!] Too many consecutive failures. Check session cookies.\033[0m\n";
                        return;
                    }
                    continue;
                }

                // Extract redirect parameters
                $createBody = $createRes['body'];
                $reportId = '';
                $hash = '';
                $videoId = '';
                $sid = $pageSid;
                $exactTimer = '1';
                $watchCountdown = max(5, $timer);

                if (preg_match('/window\.location\.href\s*=\s*["\']([^"\']+)["\']/i', $createBody, $redirectMatch)) {
                    $redirUrl = $redirectMatch[1];
                    $parsedQuery = [];
                    $qStr = parse_url($redirUrl, PHP_URL_QUERY);
                    if ($qStr) {
                        parse_str($qStr, $parsedQuery);
                        $reportId   = $parsedQuery['report_id'] ?? '';
                        $hash       = $parsedQuery['hash'] ?? '';
                        $videoId    = $parsedQuery['video_id'] ?? '';
                        $sid        = $parsedQuery['sid'] ?? $pageSid;
                        $exactTimer = $parsedQuery['timer'] ?? '1';
                        $watchCountdown = max((int)$exactTimer + 2, $timer + 2, 3);
                    }
                }

                if (empty($reportId) && preg_match('/report_id[=:]\s*["\']?(\d+)["\']?/i', $createBody, $rm)) {
                    $reportId = $rm[1];
                }
                if (empty($hash) && preg_match('/hash[=:]\s*["\']([a-f0-9]{32})["\']?/i', $createBody, $hm)) {
                    $hash = $hm[1];
                }

                if (empty($reportId) || empty($hash)) {
                    $consecutiveSkips++;
                    $isCaptchaGate = (stripos($createBody, 'h-captcha') !== false || stripos($createBody, 'не робот') !== false);
                    $skipReason = $isCaptchaGate
                        ? 'Robot verification (hCaptcha) required on Aviso'
                        : 'Task token expired or already completed';
                    echo "      \033[33m[!] {$skipReason} ({$consecutiveSkips}/5). Skipping...\033[0m\n";

                    if ($consecutiveSkips >= 5) {
                        $consecutiveSkips = 0;
                        if (!$this->waitForNewTasks('Skipped 5 tasks in a row (' . ($isCaptchaGate ? 'solve hCaptcha in browser or wait' : 'no valid tasks available') . ').')) {
                            return;
                        }
                        break;
                    }

                    sleep(2);
                    continue;
                }

                // Step 3: Countdown watch timer
                if (!$this->countdown($watchCountdown, "Watching #{$taskId}")) {
                    return;
                }

                // Step 4: Confirm reward using exact server timer token
                $confirmPayload = [
                    'hash'      => $hash,
                    'sid'       => $sid,
                    'task_id'   => $taskId,
                    'report_id' => $reportId,
                    'video_id'  => $videoId,
                    'timer'     => $exactTimer
                ];

                $confirmRes = $this->request(
                    'https://aviso.bz/ajax/earnings/ajax-youtube-external.php',
                    'POST',
                    $confirmPayload,
                    $acc,
                    'https://aviso.bz/tasks-youtube',
                    true
                );

                $confirmJson = json_decode($confirmRes['body'], true);

                if (!empty($confirmJson) && ($confirmJson['error'] === false || $confirmJson['error'] === 0)) {
                    $credited = $cost;
                    if (!empty($confirmJson['html']) && preg_match('/<b>([0-9.,]+)<\/b>\s*руб/iu', $confirmJson['html'], $crM)) {
                        $credited = $crM[1] . ' руб.';
                    }
                    echo "      \033[92m[✓] SUCCESS!\033[0m Credited: \033[92m+{$credited}\033[0m\n";
                    $consecutiveFails = 0;
                    $consecutiveSkips = 0;
                } else {
                    $errText = 'Confirmation rejected';
                    if (!empty($confirmJson['html'])) {
                        $errText = trim(strip_tags($confirmJson['html']));
                    } elseif (!empty($confirmJson['error']) && is_string($confirmJson['error'])) {
                        $errText = $confirmJson['error'];
                    }
                    echo "      \033[31m[x] FAILED:\033[0m {$errText}\n";
                }

                $pause = rand(3, 6);
                sleep($pause);
            }
        }
    }
}

// CLI Execution
if (basename(__FILE__) === basename($_SERVER['SCRIPT_FILENAME'] ?? '')) {
    $autoFlag = in_array('--auto', $argv ?? [], true) || in_array('--start', $argv ?? [], true);
    $bot = new AvisoYoutubeBot();
    $bot->run($autoFlag);
}

<?php

declare(strict_types=1);

/**
 * PHP cURL 示例脚本。
 *
 * 使用说明：
 * 1. 该脚本演示了如何使用 cURL 完成常见的 HTTP 请求，包括 GET、POST（JSON 与表单）、
 *    自定义请求头、响应数据处理、错误处理、超时控制与 SSL 证书验证选项等。
 * 2. 以 CLI 方式运行：`php examples/curl_example.php --run`。
 *    - 若只想查看帮助，可直接运行 `php examples/curl_example.php`。
 *    - 脚本默认不会在被 include 时执行网络请求，便于按需引用。
 * 3. 示例依赖 `httpbin.org` 提供的在线 HTTP 测试接口，运行前请确保当前环境可以访问互联网。
 * 4. 可选参数：
 *    - `--skip-slow`：跳过可能需要较长时间的超时示例。
 *
 * 目录：
 * - CurlClient::request()  可复用的 HTTP 请求封装函数。
 * - runExample()           用于统一打印示例输出与捕获异常。
 * - 一系列以 example 前缀命名的函数，展示不同的 cURL 用法。
 */

/**
 * 封装 cURL 请求的简单客户端，提供常用配置项。
 */
class CurlClient
{
    /** 默认的请求超时时间（秒） */
    private const DEFAULT_TIMEOUT = 10.0;

    /**
     * 发送 HTTP 请求，并返回响应信息。
     *
     * @param string               $url     请求地址
     * @param string               $method  HTTP 方法，默认 GET
     * @param array<string, mixed> $options 请求选项，支持：
     *                                      - query           array  查询参数
     *                                      - headers         array  自定义请求头
     *                                      - json            mixed  JSON 正文内容
     *                                      - form_params     array  表单正文内容
     *                                      - timeout         float  请求超时时间（秒）
     *                                      - connect_timeout float  建立连接超时时间（秒）
     *                                      - verify          bool   是否校验证书（默认 true）
     *
     * @return array<string, mixed> 包含状态码、响应头、原始正文、JSON 解码结果与调试信息
     *
     * @throws \RuntimeException 当 cURL 执行失败时抛出，错误信息与代码来自 cURL
     */
    public static function request(string $url, string $method = 'GET', array $options = []): array
    {
        $method = strtoupper($method);
        $query = $options['query'] ?? [];
        $headers = $options['headers'] ?? [];
        $jsonBody = $options['json'] ?? null;
        $formParams = $options['form_params'] ?? null;
        $timeout = isset($options['timeout']) ? (float)$options['timeout'] : self::DEFAULT_TIMEOUT;
        $connectTimeout = isset($options['connect_timeout']) ? (float)$options['connect_timeout'] : 5.0;
        $verify = $options['verify'] ?? true;

        if (!empty($query)) {
            $url = self::buildUrlWithQuery($url, $query);
        }

        $curl = curl_init();

        $curlOptions = [
            CURLOPT_URL            => $url,
            CURLOPT_CUSTOMREQUEST  => $method,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_HEADER         => true,
            CURLOPT_TIMEOUT        => $timeout,
            CURLOPT_CONNECTTIMEOUT => $connectTimeout,
        ];

        // 设置请求正文与 Content-Type
        if ($jsonBody !== null) {
            $curlOptions[CURLOPT_POSTFIELDS] = json_encode($jsonBody, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            $headers = self::mergeHeaders($headers, ['Content-Type' => 'application/json']);
        } elseif ($formParams !== null) {
            $curlOptions[CURLOPT_POSTFIELDS] = http_build_query($formParams, '', '&', PHP_QUERY_RFC3986);
            $headers = self::mergeHeaders($headers, ['Content-Type' => 'application/x-www-form-urlencoded']);
        } elseif (in_array($method, ['POST', 'PUT', 'PATCH', 'DELETE'], true) && !isset($curlOptions[CURLOPT_POSTFIELDS])) {
            // 某些服务器要求非 GET 请求必须携带正文，此处可传空字符串满足要求
            $curlOptions[CURLOPT_POSTFIELDS] = '';
        }

        // 自定义请求头
        if (!empty($headers)) {
            $curlOptions[CURLOPT_HTTPHEADER] = self::formatHeaders($headers);
        }

        // SSL 证书验证选项
        if ($verify === false) {
            $curlOptions[CURLOPT_SSL_VERIFYPEER] = false;
            $curlOptions[CURLOPT_SSL_VERIFYHOST] = false;
        } else {
            $curlOptions[CURLOPT_SSL_VERIFYPEER] = true;
            $curlOptions[CURLOPT_SSL_VERIFYHOST] = 2;
        }

        curl_setopt_array($curl, $curlOptions);

        try {
            $rawResponse = curl_exec($curl);
            if ($rawResponse === false) {
                throw new \RuntimeException(curl_error($curl), curl_errno($curl));
            }

            $info = curl_getinfo($curl);
            $headerSize = $info['header_size'] ?? 0;
            $headerString = substr($rawResponse, 0, $headerSize);
            $body = substr($rawResponse, $headerSize);

            $parsedHeaders = self::parseHeaders($headerString);
            $decodedJson = self::decodeJsonBody($body, (string)($parsedHeaders['Content-Type'] ?? ''));

            return [
                'status_code' => (int)($info['http_code'] ?? 0),
                'headers'     => $parsedHeaders,
                'body'        => $body,
                'json'        => $decodedJson,
                'info'        => $info,
            ];
        } finally {
            curl_close($curl);
        }
    }

    /**
     * 追加查询参数到 URL。
     */
    private static function buildUrlWithQuery(string $url, array $query): string
    {
        $queryString = http_build_query($query, '', '&', PHP_QUERY_RFC3986);
        if ($queryString === '') {
            return $url;
        }

        $separator = strpos($url, '?') === false ? '?' : '&';

        return $url . $separator . $queryString;
    }

    /**
     * 合并请求头，后者覆盖前者。
     */
    private static function mergeHeaders(array $original, array $additional): array
    {
        foreach ($additional as $name => $value) {
            $original[$name] = $value;
        }

        return $original;
    }

    /**
     * 将关联数组形式的请求头转换为 cURL 可接受的格式。
     */
    private static function formatHeaders(array $headers): array
    {
        $formatted = [];
        foreach ($headers as $name => $value) {
            $formatted[] = sprintf('%s: %s', $name, $value);
        }

        return $formatted;
    }

    /**
     * 解析原始响应头字符串。
     */
    private static function parseHeaders(string $headerString): array
    {
        $headers = [];
        $headerString = trim($headerString);
        if ($headerString === '') {
            return $headers;
        }

        // cURL 在遇到重定向时会返回多个响应头块，只保留最后一个
        $blocks = preg_split("/\r\n\r\n/", $headerString);
        $lastBlock = end($blocks) ?: '';
        $lines = preg_split("/\r\n/", $lastBlock) ?: [];

        foreach ($lines as $index => $line) {
            if ($index === 0 && stripos($line, 'HTTP/') === 0) {
                $headers['Status-Line'] = $line;
                continue;
            }

            if (strpos($line, ':') === false) {
                continue;
            }

            [$name, $value] = explode(':', $line, 2);
            $headers[trim($name)] = trim($value);
        }

        return $headers;
    }

    /**
     * 尝试将响应体解析为 JSON。
     */
    private static function decodeJsonBody(string $body, string $contentType)
    {
        if ($body === '') {
            return null;
        }

        if (stripos($contentType, 'application/json') === false && stripos($contentType, '+json') === false) {
            return null;
        }

        $decoded = json_decode($body, true);

        return json_last_error() === JSON_ERROR_NONE ? $decoded : null;
    }
}

/**
 * 打印示例标题，并捕获执行过程中的异常。
 */
function runExample(string $title, callable $callback): void
{
    $separator = str_repeat('=', 80);
    echo PHP_EOL . $separator . PHP_EOL;
    echo $title . PHP_EOL;
    echo str_repeat('-', 80) . PHP_EOL;

    try {
        $result = $callback();
        echo '状态码: ' . $result['status_code'] . PHP_EOL;
        echo '响应头: ' . json_encode($result['headers'], JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT) . PHP_EOL;

        if ($result['json'] !== null) {
            echo 'JSON 解析结果:' . PHP_EOL;
            echo json_encode($result['json'], JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT) . PHP_EOL;
        } else {
            echo '原始正文:' . PHP_EOL;
            echo $result['body'] . PHP_EOL;
        }
    } catch (\Throwable $exception) {
        echo '请求失败: ' . $exception->getMessage() . PHP_EOL;
        echo '错误码: ' . $exception->getCode() . PHP_EOL;
    }
}

/**
 * 1. 基本的 GET 请求。
 */
function exampleBasicGet(): array
{
    return CurlClient::request('https://httpbin.org/get');
}

/**
 * 2. 带查询参数的 GET 请求。
 */
function exampleGetWithQuery(): array
{
    return CurlClient::request(
        'https://httpbin.org/get',
        'GET',
        [
            'query' => [
                'framework' => 'MixPHP',
                'topic'     => 'curl',
            ],
        ]
    );
}

/**
 * 3. 发送 JSON 数据的 POST 请求。
 */
function examplePostJson(): array
{
    return CurlClient::request(
        'https://httpbin.org/post',
        'POST',
        [
            'json' => [
                'title'       => 'PHP cURL 示例',
                'description' => '通过 cURL 发送 JSON 数据。',
                'tags'        => ['php', 'curl', 'json'],
            ],
        ]
    );
}

/**
 * 4. 发送表单数据的 POST 请求。
 */
function examplePostForm(): array
{
    return CurlClient::request(
        'https://httpbin.org/post',
        'POST',
        [
            'form_params' => [
                'username' => 'mix',
                'password' => 's3cret',
            ],
        ]
    );
}

/**
 * 5. 设置自定义请求头并处理 JSON 响应数据。
 */
function exampleCustomHeaders(): array
{
    $result = CurlClient::request(
        'https://httpbin.org/anything',
        'GET',
        [
            'headers' => [
                'X-Request-ID' => uniqid('mix-', true),
                'Accept'       => 'application/json',
            ],
        ]
    );

    // 在示例中演示如何读取解析后的 JSON 数据
    if (isset($result['json']['headers'])) {
        echo '服务器收到的自定义请求头:' . PHP_EOL;
        echo json_encode($result['json']['headers'], JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT) . PHP_EOL;
    }

    return $result;
}

/**
 * 6. 处理异常：请求不存在的域名，展示错误捕获。
 */
function exampleErrorHandling(): array
{
    return CurlClient::request(
        'https://non-existent-domain.mixphp',
        'GET',
        [
            'connect_timeout' => 2,
            'timeout'         => 5,
        ]
    );
}

/**
 * 7. 设置超时时间，访问延迟接口触发超时。
 */
function exampleTimeout(): array
{
    return CurlClient::request(
        'https://httpbin.org/delay/5',
        'GET',
        [
            'timeout'         => 2,
            'connect_timeout' => 2,
        ]
    );
}

/**
 * 8. 调整 SSL 验证选项。
 */
function exampleSslVerification(): array
{
    return CurlClient::request(
        'https://httpbin.org/get',
        'GET',
        [
            'verify' => false,
        ]
    );
}

/**
 * 运行所有示例。
 */
function runAllExamples(bool $skipSlowExamples): void
{
    runExample('1. 基本 GET 请求', 'exampleBasicGet');
    runExample('2. 带参数的 GET 请求', 'exampleGetWithQuery');
    runExample('3. JSON POST 请求', 'examplePostJson');
    runExample('4. 表单 POST 请求', 'examplePostForm');
    runExample('5. 自定义请求头与响应处理', 'exampleCustomHeaders');

    // 错误处理示例会抛出异常，在 runExample 中统一捕获
    runExample('6. 错误处理与异常捕获', 'exampleErrorHandling');

    if (!$skipSlowExamples) {
        runExample('7. 超时设置示例', 'exampleTimeout');
    } else {
        echo PHP_EOL . '已跳过超时示例（添加 --skip-slow 即可跳过）。' . PHP_EOL;
    }

    runExample('8. SSL 证书验证选项示例', 'exampleSslVerification');
}

if (PHP_SAPI === 'cli' && realpath($_SERVER['SCRIPT_FILENAME']) === __FILE__) {
    $arguments = $argv;
    array_shift($arguments);

    $shouldRun = in_array('--run', $arguments, true);
    $skipSlow = in_array('--skip-slow', $arguments, true);

    if ($shouldRun) {
        runAllExamples($skipSlow);
    } else {
        echo 'PHP cURL 示例脚本' . PHP_EOL;
        echo '-----------------' . PHP_EOL;
        echo '用法：' . PHP_EOL;
        echo '  php examples/curl_example.php --run [--skip-slow]' . PHP_EOL;
        echo PHP_EOL;
        echo '说明：' . PHP_EOL;
        echo '  --run       执行全部示例。' . PHP_EOL;
        echo '  --skip-slow 跳过超时示例，避免执行耗时的请求。' . PHP_EOL;
    }
}

<?php
/**
 * Author: Amir Hossein Jahani | iAmir.net
 * Copyright (c) 2026. Powered by iamir.net
 *
 * A connector that calls an exchange's HTTP API itself, through
 * iAmirNet\Curl: the hosts and the switch to a backup one, the cURL options
 * including the proxy, the request, and the reading of an answer into the
 * shared response shape. An exchange adds its own authentication, in
 * prepare(), and its own return-code table, in normalize().
 */

namespace iAmirNet\Exchange;

use iAmirNet\Curl\iCurl;

abstract class HttpConnector extends Connector
{
    /**
     * The hosts come from the section.
     */
    public function __construct($key = null, $secret = null, array $config = [])
    {
        $this->host = static::HOST;
        $this->backup = static::HOST_BACKUP;
        parent::__construct($key, $secret, $config);
    }

    /**
     * Tests the connectivity of the section.
     *
     * @return array
     */
    public function ping(): array
    {
        return $this->request('GET', static::PATH_PING);
    }

    /**
     * Reads the exchange's clock.
     *
     * @return array
     */
    public function time(): array
    {
        return $this->request('GET', static::PATH_TIME);
    }

    /**
     * The hosts of the section.
     */
    const HOST = '';
    const HOST_BACKUP = '';

    /**
     * Endpoints every section has.
     */
    const PATH_PING = '';
    const PATH_TIME = '';

    /**
     * @var string The host requests go to.
     */
    public $host = '';

    /**
     * @var string The host used when the primary one cannot be reached.
     */
    public $backup = '';

    /**
     * @var string The scheme of the base url.
     */
    public $scheme = 'https';

    /**
     * @var bool Whether a transport failure is retried once on the backup host.
     */
    public $fallback = true;

    /**
     * Switches to the backup host of the section.
     *
     * @return $this
     */
    public function on_backup()
    {
        if ($this->backup) {
            $host = $this->host;
            $this->host = $this->backup;
            $this->backup = $host;
        }
        return $this;
    }

    /**
     * The cURL options of a request: the connector's defaults, the proxy,
     * then the per-request ones. 'CURl_I_RAW' keeps iCurl from re-encoding
     * the body, so a signed body stays exactly as it was signed.
     *
     * @param array $options Extra options for this call.
     * @return array
     */
    public function curl(array $options = []): array
    {
        $all = [
            CURLOPT_TIMEOUT => (int)$this->timeout,
            CURLOPT_CONNECTTIMEOUT => (int)$this->connect_timeout,
            CURLOPT_ENCODING => 'gzip',
            'CURl_I_RAW' => true,
            'CURl_I_HEADERS' => true,
        ];
        $proxy = Proxy::curl($this->proxy);
        if ($proxy)
            $all['CURl_I_PROXY'] = $proxy;
        foreach ($this->options as $index => $value)
            $all[$index] = $value;
        foreach ($options as $index => $value)
            $all[$index] = $value;
        return $all;
    }

    /**
     * Sends a request and returns it in the shape of Response.
     *
     * @param string $method The HTTP method.
     * @param string $path The endpoint path, starting with a slash.
     * @param array $params Query parameters.
     * @param mixed $data The request body.
     * @param string $auth One of the AUTH_* types.
     * @param array $headers Extra headers, which override the built ones.
     * @param array $options Extra cURL options for this call only.
     * @param string|null $host The host to use, for the backup retry.
     * @return array
     */
    public function request(string $method, string $path, array $params = [], $data = null, string $auth = self::AUTH_NONE, array $headers = [], array $options = [], $host = null): array
    {
        $method = strtoupper($method);
        $refusal = $this->missing($auth);
        if ($refusal)
            return $this->refuse($refusal[0], $refusal[1]);

        $request = $this->prepare($method, $path, $params, $data, $auth, $headers);
        $base = $this->scheme . '://' . ($host ?: $this->host);
        $result = iCurl::request($base, $request['path'], [], $request['body'] === '' ? null : $request['body'], $request['headers'], $method, $this->curl($options));
        $this->last = $result;

        $response = $this->normalize($result);
        if (!$response['status'] && $host === null && $this->fallback && $this->backup && $this->unreachable($result))
            return $this->request($method, $path, $params, $data, $auth, $headers, $options, $this->backup);

        if (!$response['status'] && $this->throw)
            throw $this->exception($response);
        return $response;
    }

    /**
     * Builds the path, the body and the headers of a request, which is where
     * an exchange's own authentication goes.
     *
     * @param string $method The HTTP method, uppercase.
     * @param string $path The endpoint path.
     * @param array $params Query parameters.
     * @param mixed $data The request body.
     * @param string $auth One of the AUTH_* types.
     * @param array $headers Extra headers.
     * @return array ['path' => string, 'body' => string, 'headers' => array]
     */
    abstract protected function prepare(string $method, string $path, array $params, $data, string $auth, array $headers): array;

    /**
     * Says what a request needs and does not have, so that a call which
     * cannot possibly work never leaves the process.
     *
     * @param string $auth One of the AUTH_* types.
     * @return array|null [code, message] or null when the call can be made.
     */
    protected function missing(string $auth)
    {
        if ($auth === static::AUTH_NONE)
            return null;
        if (!$this->key)
            return [-1002, 'The request requires an API key.'];
        if ($auth === static::AUTH_SIGNED && !$this->secret)
            return [-1022, 'The request requires an API secret to sign with.'];
        return null;
    }

    /**
     * Turns the transport result into a response. An exchange overrides this
     * to read its own error payload and name its own codes.
     *
     * @param array $result The iCurl result.
     * @return array
     */
    protected function normalize(array $result): array
    {
        $http = static::http_of($result);
        $payload = isset($result['response']) ? $result['response'] : null;
        if (is_string($payload))
            $payload = iCurl::json_decode($payload);
        $status = (bool)(isset($result['status']) ? $result['status'] : false);
        return Response::make([
            'status' => $status,
            'exchange' => static::EXCHANGE,
            'section' => static::SECTION,
            'http' => $http,
            'message' => $status ? null : (isset($result['message']) && $result['message'] ? $result['message'] : null),
            'data' => $status ? $payload : null,
            'error' => $status ? null : $payload,
            'rate_limited' => Response::is_rate_limited($http),
            'banned' => $http === 418,
            'unknown' => Response::is_unknown($http),
            'time' => isset($result['executed_time']) ? $result['executed_time'] : null,
            'raw' => $result,
        ]);
    }

    /**
     * Tells whether a result failed before the server answered, which is the
     * only case worth retrying on the backup host.
     *
     * @param array $result The iCurl result.
     * @return bool
     */
    protected function unreachable(array $result): bool
    {
        return static::http_of($result) === 0;
    }

    /**
     * Reads the HTTP status out of a transport result.
     *
     * @param array $result The iCurl result.
     * @return int
     */
    protected static function http_of(array $result): int
    {
        return (int)(isset($result['request_info']['http_code']) ? $result['request_info']['http_code'] : 0);
    }

}

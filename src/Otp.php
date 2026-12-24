<?php

namespace Teckwei1993\Otp;

use Illuminate\Contracts\Cache\LockProvider;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use InvalidArgumentException;
use RuntimeException;

class Otp
{
    private $format = 'numeric';
    private $customize;
    private $length = 6;
    private $separator = '-';
    private $sensitive = false;
    private $expires = 15;
    private $attempts = 5;
    private $repeated = true;
    private $disposable = true;
    private $prefix = 'OTPPX_';
    private $data;
    private $skip = false;
    private $demo = false;
    private $demo_passwords = ['1234','123456','12345678'];

    public function __construct()
    {
        foreach (['format', 'customize', 'length', 'separator', 'sensitive', 'expires', 'attempts', 'repeated', 'disposable', 'prefix', 'data', 'demo', 'demo_passwords'] as $property) {
            $this->{$property} = config('otp.'.$property, $this->{$property});
        }
    }

    public function __call(string $method, $params)
    {
        if(substr($method, 0, 3) != 'set'){
            return;
        }

        $property = Str::camel(substr($method, 3));
        if(! property_exists($this, $property)){
            return;
        }

        $this->{$property} = $params[0] ?? null;
        if($property == 'customize'){
            $this->format = 'customize';
        }
        return $this;
    }

    public function generate(?string $identifier = null, array $options = []): string
    {
        if(!empty($options)) foreach(['format','customize','length','separator','sensitive','expires','repeated','prefix','data'] as $value){
            if(isset($options[$value])) $this->{$value} = $options[$value];
        }

        $identifier ??= session()->getId();

        return $this->withIdentifierLock($identifier, function () use ($identifier) {
            $codes = $this->repeated ? $this->readData($identifier, []) : [];
            $password = $this->generateNewPassword();
            if (!$this->sensitive) {
                $password = strtoupper($password);
            }

            $lifetime = (int) ($this->expires * 60);
            if ($lifetime < 1) {
                throw new InvalidArgumentException('The OTP expiry must be positive.');
            }
            $now = time();
            $codes[md5($password)] = [
                'expires' => $now + $lifetime,
                'retain_until' => $now + 3 * $lifetime,
                'data' => $this->data,
            ];
            $this->writeCodes($identifier, $codes);

            return $password;
        });
    }

    public function validate(?string $identifier = null, ?string $password = null, array $options = []): object
    {
        if(!empty($options)) foreach(['attempts','sensitive','disposable'] as $value){
            if(isset($options[$value])) $this->{$value} = $options[$value];
        }

        $skip = $options['skip'] ?? $this->skip;
        $this->skip = false;

        if($password === null){
            if($identifier === null){
                throw new \Exception("Validate parameter can not be null");
            }
            $password = $identifier;
            $identifier = null;
        }

        if ($this->demo && app()->environment(['local', 'testing']) && in_array($password, $this->demo_passwords)) {
            return (object) [
                'status' => true,
                'demo' => true
            ];
        }

        $identifier ??= session()->getId();

        return $this->withIdentifierLock($identifier, function () use ($identifier, $password, $skip) {
            return $this->validateCode($identifier, $password, $skip);
        });
    }

    private function validateCode(string $identifier, string $password, $skip): object
    {
        $attemptKey = '_attempt_'.$identifier;
        $attempt = $this->readData($attemptKey, 0);
        if ($attempt >= $this->attempts) {
            return (object) ['status' => false, 'error' => 'max_attempt'];
        }

        $codes = $this->readData($identifier, []);
        if (!$this->sensitive) {
            $password = strtoupper($password);
        }

        $codeKey = md5($password);
        $code = $codes[$codeKey] ?? null;
        if ($code === null) {
            $this->writeData($attemptKey, $attempt + 1);
            return (object) ['status' => false, 'error' => 'invalid'];
        }

        if (time() >= $code['expires']) {
            $this->writeData($attemptKey, $attempt + 1);
            return (object) ['status' => false, 'error' => 'expired'];
        }

        $response = ['status' => true];
        if (!empty($code['data'])) {
            $response['data'] = $code['data'];
        }

        if (!$skip) {
            if ($this->disposable) {
                if (!$this->deleteData($identifier)) {
                    throw new RuntimeException('Unable to consume the OTP.');
                }
            } else {
                unset($codes[$codeKey]);
                $this->writeCodes($identifier, $codes);
            }
        }

        $this->deleteData($attemptKey);

        return (object) $response;
    }

    public function forget(?string $identifier = null, ?string $password = null)
    {
        $identifier ??= session()->getId();

        return $this->withIdentifierLock($identifier, function () use ($identifier, $password) {
            if ($password === null) {
                $this->deleteData($identifier);
                return true;
            }

            $codes = $this->readData($identifier, []);
            $codeKey = md5($this->sensitive ? $password : strtoupper($password));
            if (!isset($codes[$codeKey])) {
                return false;
            }

            unset($codes[$codeKey]);
            $this->writeCodes($identifier, $codes);

            return true;
        });
    }

    public function resetAttempt(?string $identifier = null)
    {
        $identifier ??= session()->getId();

        return $this->withIdentifierLock($identifier, function () use ($identifier) {
            $this->deleteData('_attempt_'.$identifier);
            return true;
        });
    }

    private function generateNewPassword(): string
    {
        $formats = [
            'string' => $this->sensitive ? '23456789abcdefghjkmnpqrstuvwxyzABCDEFGHJKMNPQRSTUVWXYZ' : '23456789ABCDEFGHJKLMNPQRSTUVWXYZ',
            'numeric' => '0123456789',
            'numeric-no-zero' => '123456789',
            'customize' => $this->customize,
        ];

        $alphabet = $formats[$this->format] ?? null;
        $characters = is_string($alphabet) ? preg_split('//u', $alphabet, -1, PREG_SPLIT_NO_EMPTY) : [];
        if (!$characters) {
            throw new InvalidArgumentException('The OTP format must have a valid, non-empty alphabet.');
        }

        $lengths = is_array($this->length) ? $this->length : [$this->length];
        if (!$lengths) {
            throw new InvalidArgumentException('The OTP must have at least one segment.');
        }

        $segments = [];
        $lastIndex = count($characters) - 1;
        foreach ($lengths as $length) {
            if ((!is_int($length) && !(is_string($length) && ctype_digit($length))) || $length < 1) {
                throw new InvalidArgumentException('Each OTP segment length must be a positive integer.');
            }

            $segment = '';
            for ($index = 0; $index < $length; $index++) {
                $segment .= $characters[random_int(0, $lastIndex)];
            }
            $segments[] = $segment;
        }

        return implode($this->separator, $segments);
    }

    private function withIdentifierLock(string $identifier, callable $operation)
    {
        $store = Cache::getStore();
        if (!$store instanceof LockProvider) {
            throw new RuntimeException('The OTP cache store must support atomic locks.');
        }

        $lockKey = 'otp:lock:'.hash('sha256', $this->prefix.$identifier);

        return $store->lock($lockKey, 10)->block(5, $operation);
    }

    private function writeCodes(string $identifier, array $codes)
    {
        $now = time();
        $retainUntil = $now;
        foreach ($codes as $key => $code) {
            // Keep the original validity of codes stored before retain_until was added.
            $retention = $code['retain_until'] ?? ($code['expires'] + (int) ($this->expires * 120));
            if ($retention <= $now) {
                unset($codes[$key]);
                continue;
            }

            $codes[$key]['retain_until'] = $retention;
            $retainUntil = max($retainUntil, $retention);
        }

        if (!$codes) {
            if (!$this->deleteData($identifier)) {
                throw new RuntimeException('Unable to consume the OTP.');
            }
            return;
        }

        $this->writeData($identifier, $codes, $retainUntil - $now);
    }

    private function writeData(string $key, $value, ?int $ttl = null): void
    {
        $ttl = $ttl ?? (int) ($this->expires * 180);
        if (!Cache::put($this->prefix.$key, $value, $ttl)) {
            throw new RuntimeException('Unable to write OTP data to the cache.');
        }
    }

    private function readData(string $key, $default = null)
    {
        return Cache::get($this->prefix.$key, $default);
    }

    private function deleteData(string $key)
    {
        return Cache::forget($this->prefix.$key);
    }
}

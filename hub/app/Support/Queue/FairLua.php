<?php

declare(strict_types=1);

namespace App\Support\Queue;

/**
 * Los pasos del reparto justo en Redis (0.72.0, `FairRedisQueue`). Cada uno es un solo script: o pasa entero o no pasa,
 * así un trabajo está siempre en un solo lugar.
 *
 * Por cada cola `queues:{cola}`:
 * - `:fair:out:{ws}` (ZSET id → hora): los trabajos de ese negocio que ya están en la cola o corriendo.
 * - `:fair:wait:{ws}` (lista): los que esperan su turno, en orden.
 * - `:fair:waiting` (hash ws → cuántos): quién tiene trabajos esperando su turno.
 *
 * Las llaves salen de KEYS[1], que ya trae el prefijo de la conexión.
 */
final class FairLua
{
    /** Entrar a la cola, o esperar si el negocio ya tiene su cupo ocupado. Sin negocio o sin cupo, entra siempre. */
    private const ADMIT = <<<'LUA'
local function enter(queue, payload)
    redis.call('rpush', queue, payload)
    redis.call('rpush', queue .. ':notify', 1)
end

local function admit(queue, payload, now, window)
    local ok, job = pcall(cjson.decode, payload)
    local ws = ok and type(job) == 'table' and job['igr_ws'] or nil
    local id = ok and type(job) == 'table' and job['id'] or nil
    if window <= 0 or type(ws) ~= 'string' or type(id) ~= 'string' then
        return enter(queue, payload)
    end
    local out = queue .. ':fair:out:' .. ws
    local wait = queue .. ':fair:wait:' .. ws
    if redis.call('zscore', out, id) then
        return enter(queue, payload)
    end
    if redis.call('llen', wait) > 0 or redis.call('zcard', out) >= window then
        redis.call('rpush', wait, payload)
        redis.call('hincrby', queue .. ':fair:waiting', ws, 1)
        return
    end
    redis.call('zadd', out, now, id)
    redis.call('expire', out, 172800)
    enter(queue, payload)
end

LUA;

    /** Pasar a la cola los que esperan mientras quede cupo. */
    private const REFILL = <<<'LUA'
local function refill(queue, ws, now, window)
    local out = queue .. ':fair:out:' .. ws
    local wait = queue .. ':fair:wait:' .. ws
    local moved = 0
    while window <= 0 or redis.call('zcard', out) < window do
        local payload = redis.call('lpop', wait)
        if not payload then break end
        local ok, job = pcall(cjson.decode, payload)
        if window > 0 and ok and type(job) == 'table' and type(job['id']) == 'string' then
            redis.call('zadd', out, now, job['id'])
        end
        redis.call('rpush', queue, payload)
        redis.call('rpush', queue .. ':notify', 1)
        moved = moved + 1
    end
    if redis.call('llen', wait) == 0 then
        redis.call('hdel', queue .. ':fair:waiting', ws)
    elseif moved > 0 then
        redis.call('hincrby', queue .. ':fair:waiting', ws, -moved)
    end
    if redis.call('zcard', out) > 0 then
        redis.call('expire', out, 172800)
    end
    return moved
end

LUA;

    /** KEYS: cola · ARGV: trabajo, ahora, cupo. */
    public static function push(): string
    {
        return self::ADMIT.<<<'LUA'
admit(KEYS[1], ARGV[1], ARGV[2], tonumber(ARGV[3]))
return 1
LUA;
    }

    /** KEYS: de dónde (`:delayed` o `:reserved`), cola · ARGV: ahora, cuántos como mucho (-1 = todos), cupo. */
    public static function migrate(): string
    {
        return self::ADMIT.<<<'LUA'
local due = redis.call('zrangebyscore', KEYS[1], '-inf', ARGV[1], 'limit', 0, ARGV[2])
if next(due) ~= nil then
    redis.call('zremrangebyrank', KEYS[1], 0, #due - 1)
    for i = 1, #due do
        admit(KEYS[2], due[i], ARGV[1], tonumber(ARGV[3]))
    end
end
return due
LUA;
    }

    /** Un trabajo terminó o se aplazó: suelta su cupo y entra el siguiente. KEYS: cola · ARGV: negocio, id, ahora, cupo. */
    public static function settle(): string
    {
        return self::REFILL.<<<'LUA'
redis.call('zrem', KEYS[1] .. ':fair:out:' .. ARGV[1], ARGV[2])
return refill(KEYS[1], ARGV[1], ARGV[3], tonumber(ARGV[4]))
LUA;
    }

    /**
     * Repaso: suelta los cupos más viejos que `ARGV[2]` (un trabajo que se perdió con el servidor) y completa el cupo de
     * cada negocio que espera. KEYS: cola · ARGV: ahora, límite, cupo.
     */
    public static function sweep(): string
    {
        return self::REFILL.<<<'LUA'
local moved = 0
for _, ws in ipairs(redis.call('hkeys', KEYS[1] .. ':fair:waiting')) do
    redis.call('zremrangebyscore', KEYS[1] .. ':fair:out:' .. ws, '-inf', ARGV[2])
    moved = moved + refill(KEYS[1], ws, ARGV[1], tonumber(ARGV[3]))
end
return moved
LUA;
    }

    /** Cuántos esperan su turno, de todos los negocios. KEYS: cola. */
    public static function waiting(): string
    {
        return <<<'LUA'
local total = 0
for _, n in ipairs(redis.call('hvals', KEYS[1] .. ':fair:waiting')) do
    total = total + tonumber(n)
end
return total
LUA;
    }

    /** Vaciar la cola: también los que esperan su turno y los cupos de lo que se borra. KEYS: cola. */
    public static function clear(): string
    {
        return <<<'LUA'
local function forget(payloads)
    for _, payload in ipairs(payloads) do
        local ok, job = pcall(cjson.decode, payload)
        if ok and type(job) == 'table' and type(job['igr_ws']) == 'string' then
            redis.call('del', KEYS[1] .. ':fair:out:' .. job['igr_ws'])
        end
    end
end
forget(redis.call('lrange', KEYS[1], 0, -1))
forget(redis.call('zrange', KEYS[1] .. ':reserved', 0, -1))
local total = 0
for _, ws in ipairs(redis.call('hkeys', KEYS[1] .. ':fair:waiting')) do
    total = total + redis.call('llen', KEYS[1] .. ':fair:wait:' .. ws)
    redis.call('del', KEYS[1] .. ':fair:wait:' .. ws, KEYS[1] .. ':fair:out:' .. ws)
end
redis.call('del', KEYS[1] .. ':fair:waiting')
return total
LUA;
    }
}

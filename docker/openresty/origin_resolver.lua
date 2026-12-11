-- Origin name resolution for the cell runtime.
--
-- Resolved addresses are kept per worker for the answer's own TTL (the smallest
-- TTL among the A, AAAA and CNAME answers), never longer than five minutes. An
-- answer with a TTL of zero is never cached, so a name that must be checked on
-- every connection still is. The caller's destination check runs on every use
-- against the requesting origin's own allow and block lists, so a cached answer
-- never lets through an address that the current origin would refuse.
local resolver = require "resty.dns.resolver"
local lrucache = require "resty.lrucache"

local M = {}

local TTL_CEILING = 300
local MAXIMUM_RECORDS = 64
local cache = assert(lrucache.new(1024))

local function first_allowed(addresses, blocked, networks, blocked_networks, denied)
    for _, address in ipairs(addresses) do
        if blocked(address, networks, blocked_networks, denied) then return nil, "blocked_destination" end
    end
    return addresses[1]
end

-- Returns one address to connect to, or nil and a failure reason. `blocked`
-- is the runtime's destination check: blocked(address, networks, blocked_networks, denied).
function M.resolve(host, blocked, networks, blocked_networks, denied, response_timeout_ms)
    if host:match("^%d+%.%d+%.%d+%.%d+$") or host:find(":", 1, true) then
        if blocked(host, networks, blocked_networks, denied) then return nil, "blocked_destination" end
        return host
    end
    local cached = cache:get(host)
    if cached then return first_allowed(cached, blocked, networks, blocked_networks, denied) end
    local r = resolver:new{nameservers={"127.0.0.11"}, retrans=2, timeout=1000}
    if not r then return nil, "dns_resolution_failed" end
    -- Individual resolver timeouts include retries and TCP fallback. Race the
    -- complete A/AAAA lookup against one deadline, then close all its sockets.
    local budget = math.min(3000, math.max(500, tonumber(response_timeout_ms) or 3000))
    local query = ngx.thread.spawn(function()
        local addresses, record_count, ttl = {}, 0, TTL_CEILING
        for _, qtype in ipairs({r.TYPE_A, r.TYPE_AAAA}) do
            local answers = r:query(host, {qtype=qtype})
            if not answers or (answers.errcode and answers.errcode ~= 0) then
                return nil, "dns_resolution_failed"
            end
            record_count = record_count + #answers
            if record_count > MAXIMUM_RECORDS then return nil, "dns_response_limit" end
            for _, answer in ipairs(answers) do
                ttl = math.min(ttl, math.max(0, tonumber(answer.ttl) or 0))
                if answer.address then
                    if blocked(answer.address, networks, blocked_networks, denied) then return nil, "blocked_destination" end
                    addresses[#addresses + 1] = answer.address
                end
            end
        end
        if #addresses == 0 then return nil, "dns_resolution_failed" end
        return addresses, nil, ttl
    end)
    local deadline = ngx.thread.spawn(function()
        ngx.sleep(budget / 1000)
        return nil, "dns_resolution_timeout"
    end)
    local ok, addresses, failure, ttl = ngx.thread.wait(query, deadline)
    if coroutine.status(query) ~= "dead" then ngx.thread.kill(query) end
    if coroutine.status(deadline) ~= "dead" then ngx.thread.kill(deadline) end
    r:destroy()
    if not ok then return nil, "dns_resolution_failed" end
    if not addresses then return nil, failure end
    if ttl > 0 then cache:set(host, addresses, ttl) end
    return addresses[1]
end

return M

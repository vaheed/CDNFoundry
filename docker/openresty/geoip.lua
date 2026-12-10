-- Local MMDB handles are replaced only after a published revision opens successfully.
local M = {}
-- Recent answers per address, bounded and least recently used. They are dropped whenever a database is replaced. Outside OpenResty
-- (the module's own reload test runs on plain Lua) there is no cache and every call looks the address up.
local has_lrucache, lrucache = pcall(require, "resty.lrucache")
local remembered = has_lrucache and assert(lrucache.new(8192)) or nil
local databases = {
    geography = {environment = "GEOIP_DATABASE"},
    asn = {environment = "GEOIP_ASN_DATABASE"},
}

function M.refresh(premature)
    if premature then return end
    local ok_module, maxminddb = pcall(require, "maxminddb")
    if not ok_module then
        ngx.log(ngx.WARN, "GeoIP module unavailable: ", maxminddb)
        return
    end
    for name, entry in pairs(databases) do
        local path = os.getenv(entry.environment) or ""
        if path ~= "" then
            local stamp_file = io.open(path .. ".revision", "r")
            local stamp = ""
            if stamp_file then stamp = stamp_file:read(65) or ""; stamp_file:close() end
            if not entry.database or stamp ~= entry.stamp then
                local ok_open, database = pcall(maxminddb.open, path)
                if ok_open and database then
                    -- Each lookup finishes without yielding, so the previous handle can be collected safely.
                    entry.database, entry.stamp = database, stamp
                    if remembered then remembered:flush_all() end
                else
                    ngx.log(ngx.WARN, "GeoIP ", name, " database unavailable; retaining previous handle: ", database)
                end
            end
        end
    end
end

local function lookup(name, ip)
    local database = databases[name].database
    if not database then return nil end
    local ok, result = pcall(database.lookup, database, ip)
    if ok then return result end
end

local function remembered_answer(ip)
    if not remembered or type(ip) ~= "string" then return nil end
    local answer = remembered:get(ip)
    if not answer then
        answer = {}
        remembered:set(ip, answer)
    end
    return answer
end

function M.geography(ip)
    local answer = remembered_answer(ip)
    if answer and answer.country then return answer.country, answer.continent end
    local country, continent = M.lookup_geography(ip)
    if answer then answer.country, answer.continent = country, continent end
    return country, continent
end

function M.autonomous_system(ip)
    local answer = remembered_answer(ip)
    if answer and answer.asn then return answer.asn end
    local number = M.lookup_autonomous_system(ip)
    if answer then answer.asn = number end
    return number
end

function M.lookup_geography(ip)
    local result = lookup("geography", ip)
    if not result then return "unknown", "unknown" end
    local ok_country, country = pcall(result.get, result, "country", "iso_code")
    local ok_continent, continent = pcall(result.get, result, "continent", "code")
    return ok_country and country or "unknown", ok_continent and continent or "unknown"
end

function M.lookup_autonomous_system(ip)
    local result = lookup("asn", ip)
    if not result then return 0 end
    local ok_number, number = pcall(result.get, result, "autonomous_system_number")
    number = ok_number and tonumber(number) or 0
    if not number or number ~= number or number < 0 or number > 4294967295 then return 0 end
    return math.floor(number)
end

return M

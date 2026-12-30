local expected = os.getenv("WRK_EXPECT_BODY") or ""
local validation_errors = 0

function response(status, headers, body)
  if status ~= 200 then
    validation_errors = validation_errors + 1
    return
  end
  if body == nil or #body == 0 then
    validation_errors = validation_errors + 1
    return
  end
  if #expected > 0 and body ~= expected then
    validation_errors = validation_errors + 1
  end
end

function done(summary, latency, requests)
  io.write(string.format("VALIDATION_ERRORS %d\n", validation_errors))
end

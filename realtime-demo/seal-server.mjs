import http from "node:http";
import { createRealtime, rawSql } from "@neon/realtime/server";

const PORT = Number(process.env.REALTIME_SEAL_PORT || 8787);
const DB_NAME = process.env.NEON_DB_NAME || "neondb";
const ALLOWED_ORIGIN = process.env.REALTIME_ALLOWED_ORIGIN || "http://localhost:8000";

if (!process.env.NEON_REALTIME_SECRET) {
  console.error("Missing NEON_REALTIME_SECRET in environment");
  process.exit(1);
}

const realtime = createRealtime({
  secret: process.env.NEON_REALTIME_SECRET,
  db: DB_NAME,
});

function liveOrdersQuery(limit = 20) {
  const safeLimit = Math.max(1, Math.min(Number(limit) || 20, 100));
  return rawSql(
    "SELECT id, order_number, status, total_usd, created_at FROM live_orders ORDER BY id DESC LIMIT $1",
    [safeLimit]
  );
}

const server = http.createServer(async (req, res) => {
  res.setHeader("Access-Control-Allow-Origin", ALLOWED_ORIGIN);
  res.setHeader("Access-Control-Allow-Methods", "POST, OPTIONS");
  res.setHeader("Access-Control-Allow-Headers", "Content-Type, Authorization");

  if (req.method === "OPTIONS") {
    res.writeHead(204);
    res.end();
    return;
  }

  if (req.method === "GET" && req.url === "/health") {
    res.writeHead(200, { "Content-Type": "application/json" });
    res.end(JSON.stringify({ ok: true }));
    return;
  }

  if (req.method === "POST" && req.url === "/live-orders/seal") {
    try {
      let body = "";
      for await (const chunk of req) {
        body += chunk;
      }
      const parsed = body ? JSON.parse(body) : {};
      const sealed = await realtime.seal({ query: liveOrdersQuery(parsed.limit) });
      res.writeHead(200, { "Content-Type": "application/json" });
      res.end(JSON.stringify(sealed));
    } catch (err) {
      res.writeHead(500, { "Content-Type": "application/json" });
      res.end(JSON.stringify({ error: "Failed to seal live query" }));
      console.error(err);
    }
    return;
  }

  res.writeHead(404, { "Content-Type": "application/json" });
  res.end(JSON.stringify({ error: "Not found" }));
});

server.listen(PORT, () => {
  console.log(`Neon Realtime seal server listening on http://localhost:${PORT}`);
});

// Worker SDK — lets a codespace run recurring background work (polling a
// mailbox, syncing data, ...) without writing its own HTTP server.
//
// Fringelo's deploy pipeline only marks a deployment healthy once something
// is listening on process.env.PORT within ~25s — a codespace that never
// opens a port is rejected outright, even if its real job is just "run a
// loop forever". runScheduled() opens that port for you (a trivial /health
// 200) and then calls your function on an interval, so your own code stays
// just the actual work.
import http from 'node:http';

function runScheduled(fn, intervalMs, options = {}) {
  const port = options.port || process.env.PORT || 3000;
  let running = false;

  const server = http.createServer((req, res) => {
    res.writeHead(200, { 'Content-Type': 'text/plain' });
    res.end('ok');
  });
  server.listen(port);

  const tick = async () => {
    if (running) return; // overlap protection: skip this tick if the last one is still running
    running = true;
    try {
      await fn();
    } catch (error) {
      console.error('workerSDK: scheduled run failed:', error.message);
    } finally {
      running = false;
    }
  };

  const timer = setInterval(tick, intervalMs);
  if (options.runImmediately !== false) tick();

  return {
    stop: () => {
      clearInterval(timer);
      server.close();
    }
  };
}

export default { runScheduled };

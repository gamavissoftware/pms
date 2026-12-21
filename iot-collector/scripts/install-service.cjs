/**
 * Registers the collector as a Windows Service so it starts at boot, before
 * anyone logs in, and restarts itself if it ever crashes.
 *
 *   npm run build
 *   node scripts/install-service.cjs     (from an Administrator prompt)
 *
 * NOTE FOR WHOEVER PACKAGES AN UPDATE: node-windows puts the service wrapper
 * in a "daemon" folder beside the SCRIPT, which is dist/index.js - so the exe
 * Windows starts lives at dist/daemon/gamavismachinedatacollector.exe.
 *
 * Never ship dist/ in an update package. On 21 Dec 2026 we did, it replaced
 * dist/ on the plant PC, the daemon folder went with it, and "net start" then
 * answered "System error 2 - the system cannot find the file specified" on a
 * service that was still registered. Ship src/ and let the PC build.
 */
const path = require('path');
const fs = require('fs');

let Service;
try {
  ({ Service } = require('node-windows'));
} catch {
  console.error('node-windows is not installed. On the Windows machine run:  npm install node-windows');
  process.exit(1);
}

const root = path.resolve(__dirname, '..');
const entry = path.join(root, 'dist', 'index.js');
if (!fs.existsSync(entry)) {
  console.error(`Build output missing: ${entry}\nRun "npm run build" first.`);
  process.exit(1);
}
if (!fs.existsSync(path.join(root, 'config.json'))) {
  console.error('config.json not found. Copy config.example.json to config.json and edit it first.');
  process.exit(1);
}

const svc = new Service({
  name: 'Gamavis Machine Data Collector',
  description: 'Reads MTConnect data from the Mazak machines and forwards it to the Shubham Pack PMS.',
  script: entry,
  workingDirectory: root,
  nodeOptions: [],
  // Restart quickly, but back off so a persistent fault does not spin the CPU.
  wait: 2,
  grow: 0.5,
  maxRestarts: 40,
  env: [{ name: 'COLLECTOR_CONFIG', value: path.join(root, 'config.json') }],
});

svc.on('install', () => {
  console.log('Service installed. Starting...');
  svc.start();
});
svc.on('start', () => {
  console.log('Service started.');
  console.log('');
  console.log('Windows knows it by TWO different names, which trips people up:');
  console.log('  service name  gamavismachinedatacollector.exe   <- use this with sc');
  console.log('  display name  Gamavis Machine Data Collector    <- shown in services.msc');
  console.log('');
  console.log('To check it:   sc query gamavismachinedatacollector.exe');
  console.log(`Logs: ${path.join(root, 'logs')}`);
});
svc.on('alreadyinstalled', () => {
  console.log('Service is already registered with Windows.');
  console.log('If "net start" is failing with System error 2, the registration is stale -');
  console.log('its wrapper lives in dist\\daemon and an update that replaced dist removed it.');
  console.log('Remove the registration and run this again:');
  console.log('    sc stop gamavismachinedatacollector.exe');
  console.log('    sc delete gamavismachinedatacollector.exe');
});
svc.on('error', (e) => console.error('Service error:', e));

svc.install();

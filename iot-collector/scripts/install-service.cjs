/**
 * Registers the collector as a Windows Service so it starts at boot, before
 * anyone logs in, and restarts itself if it ever crashes.
 *
 *   npm run build
 *   node scripts/install-service.cjs     (from an Administrator prompt)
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
  console.log('Check it in services.msc as "Gamavis Machine Data Collector".');
  console.log(`Logs: ${path.join(root, 'logs')}`);
});
svc.on('alreadyinstalled', () => console.log('Service is already installed. Uninstall it first to reinstall.'));
svc.on('error', (e) => console.error('Service error:', e));

svc.install();

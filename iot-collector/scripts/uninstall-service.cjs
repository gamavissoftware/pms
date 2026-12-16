/** Removes the Windows Service. Run from an Administrator prompt. */
const path = require('path');
let Service;
try { ({ Service } = require('node-windows')); }
catch { console.error('node-windows is not installed.'); process.exit(1); }

const root = path.resolve(__dirname, '..');
const svc = new Service({
  name: 'Gamavis Machine Data Collector',
  script: path.join(root, 'dist', 'index.js'),
});
svc.on('uninstall', () => console.log('Service uninstalled.'));
svc.on('doesnotexist', () => console.log('Service is not installed.'));
svc.uninstall();

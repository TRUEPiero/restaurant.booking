const {spawnSync} = require('node:child_process');
const fs = require('node:fs');
const os = require('node:os');
const path = require('node:path');

const php = process.env.PHP_BINARY || 'php';
const flags = ['-d', 'zend.assertions=1', '-d', 'assert.exception=1', '-d', 'assert.active=1'];
const requested = process.argv.slice(2);
const suites = ['availability', 'bookingerrors', 'integrationinstall', 'integrations', 'reservationservices', 'schema', 'hallsave', 'parallel', 'iiko', 'iikoclient', 'iikoqueue'];

function run(command, args) {
    const result = spawnSync(command, args, {cwd: __dirname, stdio: 'inherit'});
    if (result.error) {
        console.error(result.error.message);
    }
    return result.status === 0;
}

function main() {
    if (requested.some(flag => !['--bitrix', '--database'].includes(flag))) {
        console.error('Usage: node tests/run.js [--bitrix] [--database]');
        return 2;
    }
    const check = "exit(extension_loaded('mbstring') && ini_get('zend.assertions') == 1 && ini_get('assert.exception') && ini_get('assert.active') ? 0 : 1);";
    if (!run(php, [...flags, '-r', check])) {
        console.error('Required: PHP CLI, mbstring, zend.assertions=1, assert.exception=1');
        return 2;
    }

    const jobs = suites.map(name => [php, [...flags, name + '.php']]);
    // options.php объявляет глобальные функции, каждому POST нужен отдельный процесс.
    for (let scenario = 0; scenario < 8; scenario++) {
        jobs.push([php, [...flags, 'iikooptions.php', String(scenario)]]);
    }
    for (const file of fs.readdirSync(__dirname).filter(name => name.endsWith('.test.js'))) {
        jobs.push([process.execPath, [file]]);
    }
    for (const flag of new Set(requested)) {
        const key = 'BOOKING_TEST_' + flag.slice(2).toUpperCase();
        const file = process.env[key];
        if (!file || !path.isAbsolute(file) || !fs.existsSync(file)) {
            console.error(key + ': missing isolated PHP test script');
            return 2;
        }
        jobs.push([php, [...flags, file]]);
    }

    const temp = fs.mkdtempSync(path.join(os.tmpdir(), 'restaurant-booking-'));
    try {
        for (const locale of ['ru', 'en']) {
            jobs.push([php, [...flags, 'publicbooking.php', path.join(temp, locale), locale]]);
        }
        let failed = 0;
        for (const [command, args] of jobs) {
            console.log('>', args.slice(command === php ? flags.length : 0).join(' '));
            if (!run(command, args)) {
                failed++;
            }
        }
        console.log('Total:', jobs.length, 'Failed:', failed);
        return failed ? 1 : 0;
    } finally {
        fs.rmSync(temp, {recursive: true, force: true});
    }
}

process.exitCode = main();

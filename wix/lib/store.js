const fs = require('node:fs');

/**
 * Small key/value file that survives a restart.
 * shortcut: one process writes the whole file each time, move to a database to run several instances.
 */
class JsonStore {
  constructor(file) {
    this.file = file;
    // A damaged file stops the service here instead of being overwritten with an empty one.
    this.data = fs.existsSync(file) ? JSON.parse(fs.readFileSync(file, 'utf8')) : {};
  }

  get(key) {
    return Object.hasOwn(this.data, key) ? this.data[key] : null;
  }

  set(key, value) {
    this.save({ ...this.data, [key]: value });
  }

  deleteWhere(matches) {
    this.save(Object.fromEntries(Object.entries(this.data).filter(([key, value]) => !matches(key, value))));
  }

  save(data) {
    fs.writeFileSync(this.file + '.tmp', JSON.stringify(data), { mode: 0o600 });
    fs.renameSync(this.file + '.tmp', this.file); // a crash never leaves half a file
    this.data = data;
  }
}

module.exports = { JsonStore };

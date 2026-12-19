// Local alpha only. Read a synthetic Laravel context on stdin. No browser or network.
const assert = require('node:assert/strict');
const fs = require('node:fs');
const vm = require('node:vm');
const path = require('node:path');
const fixture = require('../docs/Stars2.0/fixtures/human.synthetic.json');
const context = JSON.parse(fs.readFileSync(0, 'utf8'));
const source = file => fs.readFileSync(path.join(__dirname, '../tools/human-extension', file), 'utf8');
const rows = [];
const cell = textContent => ({ textContent, colSpan: 1, tagName: 'TD', querySelectorAll: () => [] });
function header(name) {
  const cells = ['', '', 'Тематичні', 'І семестр', 'Тематичні', 'ІІ семестр', ''].map(cell);
  cells[0].tagName = 'TH';
  cells[1].querySelector = () => cell(name);
  cells.at(-1).querySelectorAll = () => [{ closest: () => ({}), getAttribute: () => '#i_up' }];
  rows.push({ cells });
}
function course(code, title, marks) {
  const label = cell('7-Г ' + title);
  label.closest = () => ({ getAttribute: () => '/app/group/' + code });
  const thematic = cell('');
  thematic.querySelectorAll = css => css === '.badge__item'
    ? marks.map(mark => cell(mark === 'NA' ? 'Н/А' : String(mark))) : [];
  rows.push({ cells: [cell(''), { ...cell(''), querySelector: () => label }, thematic, cell('12'), cell('10')] });
}
header('СФН');
fixture.students.forEach(({ courses }, i) => {
  header('Synthetic Student ' + (i + 1));
  courses.forEach(({ course_code, marks }, index) => {
    course(String(index + 101), index === 14 ? 'Інформатика' : course_code, marks);
  });
  course('116', 'Здоров’я, безпека та добробут', Array(i === 0 ? 8 : 7).fill(10));
});
const document = { querySelectorAll: css => css.includes('table') ? [{ rows }] : [cell('7-Г')] };
const location = { origin: 'https://lms.human.ua', pathname: '/app/group/608/analytics/assessments/thematic' };
const { readHuman, collectClass, prepareSync } = vm.runInNewContext(
  ['reader.js', 'scoring.js', 'sync.js'].map(source).join('\n') + '\n({readHuman, collectClass, prepareSync})',
  { document, location, crypto }
);
(async () => {
  let reads = 0;
  const report = await collectClass({ context, auto: true, signal: { aborted: false }, update() {}, wait() {},
    send(request) {
      if (request.mode === 'read') reads++;
      return readHuman(request);
    }
  });
  assert.equal(reads, 2);
  assert.equal(report.verified, true);
  assert.deepEqual([report.all.n, report.excluded, report.active.n, report.active.na, report.active.total],
    [1093, 211, 882, 3, 3573]);
  const { packet, mapping } = prepareSync(context, report.rows);
  assert.equal(mapping.length, 30);
  assert.ok(!JSON.stringify(packet).includes('Synthetic'));
  process.stdout.write(JSON.stringify(packet));
})();

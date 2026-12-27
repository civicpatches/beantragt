import assert from 'node:assert/strict';
import { describe, it } from 'node:test';
import { ensureDocumentTitle } from '../../src/document-title.js';
import { buildDocxZip, NAMESPACES } from '../helpers/docx-fixture.js';

const NEW_PART = 'docProps/beantragt-core.xml';
const CORE_TYPE = 'application/vnd.openxmlformats-package.core-properties+xml';
const CORE_RELATIONSHIP = 'http://schemas.openxmlformats.org/package/2006/relationships/metadata/core-properties';

function core(inner) {
  return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
    + '<cp:coreProperties xmlns:cp="http://schemas.openxmlformats.org/package/2006/metadata/core-properties"'
    + ` xmlns:dc="http://purl.org/dc/elements/1.1/">${inner}</cp:coreProperties>`;
}

/** A DOCX whose package relationships point to a core properties part. */
function withCore(content, { target = 'docProps/core.xml', part = 'docProps/core.xml' } = {}) {
  const zip = buildDocxZip({ extraContentTypes: [`<Override PartName="/${part}" ContentType="${CORE_TYPE}"/>`] });
  if (content !== null) {
    zip.file(part, content);
  }
  zip.file('_rels/.rels', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
    + '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
    + `<Relationship Id="rId1" Type="${NAMESPACES.R}/officeDocument" Target="word/document.xml"/>`
    + `<Relationship Id="rId2" Type="${CORE_RELATIONSHIP}" Target="${target}"/></Relationships>`);
  return zip;
}

const count = (text, needle) => text.split(needle).length - 1;

describe('ensureDocumentTitle', () => {
  it('adds the part, its relationship and its content type once', () => {
    const zip = buildDocxZip();
    assert.equal(ensureDocumentTitle(zip, 'Bescheid & <Anlage>'), true);
    assert.equal(ensureDocumentTitle(zip, 'Bescheid 2'), true);
    assert.match(zip.file(NEW_PART).asText(), /<dc:title>Bescheid 2<\/dc:title>/u);
    assert.equal(count(zip.file(NEW_PART).asText(), '<dc:title'), 1);
    assert.equal(count(zip.file('_rels/.rels').asText(), CORE_RELATIONSHIP), 1);
    assert.equal(count(zip.file('_rels/.rels').asText(), 'word/document.xml'), 1);
    assert.equal(count(zip.file('[Content_Types].xml').asText(), CORE_TYPE), 1);
  });

  it('replaces the title of the template and keeps its other properties', () => {
    for (const target of ['docProps/core.xml', '/docProps/core.xml']) {
      const zip = withCore(core('<dc:title>Vorlage 2019</dc:title><dc:creator>Bürgeramt</dc:creator>'), { target });
      assert.equal(ensureDocumentTitle(zip, 'Bewilligung'), true);
      const text = zip.file('docProps/core.xml').asText();
      assert.match(text, /<dc:title>Bewilligung<\/dc:title>/u);
      assert.match(text, /<dc:creator>Bürgeramt<\/dc:creator>/u);
      assert.doesNotMatch(text, /Vorlage 2019/u);
    }
  });

  it('reports the title a document brings along when none is given', () => {
    assert.equal(ensureDocumentTitle(withCore(core('<dc:title>Vorlage</dc:title>')), ''), true);
    assert.equal(ensureDocumentTitle(withCore(core('<dc:title> </dc:title>')), ''), false);
    assert.equal(ensureDocumentTitle(withCore(core('')), ''), false);
    const plain = buildDocxZip();
    assert.equal(ensureDocumentTitle(plain, ''), false);
    assert.equal(plain.file(NEW_PART), null, 'nothing is written without a title');
  });

  it('replaces an unusable part with several titles quickly', () => {
    const zip = withCore(core('<dc:title>x</dc:title>'.repeat(100_000)));
    const started = performance.now();
    assert.equal(ensureDocumentTitle(zip, 'Bescheid'), true);
    assert.ok(performance.now() - started < 5000, 'no quadratic removal');
    assert.equal(count(zip.file(NEW_PART).asText(), '<dc:title'), 1);
    assert.equal(ensureDocumentTitle(withCore(core('<dc:title>a</dc:title><dc:title>b</dc:title>')), ''), false);
  });

  it('never overwrites a part of the document and writes no unvetted entry name', () => {
    const cases = [
      withCore(null, { target: '../../outside.xml' }),
      withCore(null, { target: 'word/document.xml' }),
      withCore('<broken'),
      withCore('<other xmlns="urn:x"/>'),
      withCore('<other xmlns="urn:x"/>', { target: 'custom/core.xml', part: 'custom/core.xml' }),
    ];
    for (const zip of cases) {
      const content = () => Object.fromEntries(Object.keys(zip.files)
        .filter(name => ![NEW_PART, '_rels/.rels', '[Content_Types].xml'].includes(name))
        .map(name => [name, zip.file(name).asText()]));
      const before = content();
      assert.equal(ensureDocumentTitle(zip, 'Bescheid'), true);
      assert.deepEqual(content(), before);
      assert.match(zip.file(NEW_PART).asText(), /<dc:title>Bescheid<\/dc:title>/u);
      assert.match(zip.file('_rels/.rels').asText(), new RegExp(`Target="${NEW_PART}"`, 'u'));
    }
  });

  it('picks another name when the document uses the name of the new part', () => {
    const foreign = '<other xmlns="urn:x"/>';
    // Part names are compared without case: the ZIP guard refuses both forms.
    for (const taken of [NEW_PART, 'docProps/Beantragt-Core.XML']) {
      const zip = withCore(foreign, { target: taken, part: taken });
      assert.equal(ensureDocumentTitle(zip, 'Bescheid'), true);
      assert.equal(zip.file(taken).asText(), foreign);
      assert.match(zip.file('docProps/beantragt-core-2.xml').asText(), /<dc:title>Bescheid<\/dc:title>/u);
      assert.match(zip.file('_rels/.rels').asText(), /Target="docProps\/beantragt-core-2\.xml"/u);
    }
  });

  it('leaves a package without package relationships alone', () => {
    const zip = buildDocxZip();
    zip.remove('_rels/.rels');
    assert.equal(ensureDocumentTitle(zip, 'Bescheid'), false);
    assert.equal(zip.file(NEW_PART), null);
  });
});

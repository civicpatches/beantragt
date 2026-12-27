// Document title (dc:title in the core properties part) of a sanitized DOCX.
//
// PDF/UA-1 requires a title in the PDF metadata, and LibreOffice takes it from
// here. Gotenberg's "metadata" form field is no alternative: with it Gotenberg
// 8.40.0 converted on another path and the image descriptions got lost.

import { XMLSerializer } from '@xmldom/xmldom';
import { parseXml } from './docx-guard.js';

const PACKAGE_RELATIONSHIPS = '_rels/.rels';
const CONTENT_TYPES = '[Content_Types].xml';
const NEW_CORE_PART = 'docProps/beantragt-core';
const CORE_CONTENT_TYPE = 'application/vnd.openxmlformats-package.core-properties+xml';
const CORE_RELATIONSHIP_TYPE = 'http://schemas.openxmlformats.org/package/2006/relationships/metadata/core-properties';
const CORE_NS = 'http://schemas.openxmlformats.org/package/2006/metadata/core-properties';
const DC_NS = 'http://purl.org/dc/elements/1.1/';

function readXml(zip, name) {
  return parseXml(zip.file(name).asText().replace(/^\uFEFF/u, ''), name);
}

function writeXml(zip, name, doc) {
  zip.file(name, Buffer.from(new XMLSerializer().serializeToString(doc), 'utf8'), { binary: true, createFolders: false });
}

function elements(doc, namespace, name) {
  return Array.from(doc.getElementsByTagNameNS(namespace, name));
}

/**
 * The core properties document, or null when the part is missing or unusable.
 *
 * More than one title is invalid (OPC allows one of each property) and would
 * make the replacement below quadratic.
 */
function readCore(zip, name) {
  if (!name || !zip.file(name)) {
    return null;
  }
  try {
    const doc = readXml(zip, name);
    const root = doc.documentElement;
    const usable = root.namespaceURI === CORE_NS && root.localName === 'coreProperties'
      && elements(doc, DC_NS, 'title').length <= 1;
    return usable ? doc : null;
  } catch {
    return null;
  }
}

/** A name no part of the document has, so a new part replaces none. */
function freePartName(zip) {
  const taken = new Set(Object.keys(zip.files).map(name => name.toLowerCase()));
  let part = `${NEW_CORE_PART}.xml`;
  for (let index = 2; taken.has(part.toLowerCase()); index += 1) {
    part = `${NEW_CORE_PART}-${index}.xml`;
  }
  return part;
}

/**
 * Sets the document title, or keeps the one the document brings along.
 *
 * A usable core properties part keeps its other properties. Otherwise the
 * package points to a new part with the title only.
 *
 * @param {import('pizzip')} zip Sanitized DOCX, changed in place.
 * @param {string} title Title to set; '' keeps an existing one.
 * @returns {boolean} Whether the document has a title afterwards.
 */
export function ensureDocumentTitle(zip, title) {
  if (!zip.file(PACKAGE_RELATIONSHIPS)) {
    return false;
  }
  const relationships = readXml(zip, PACKAGE_RELATIONSHIPS);
  let relationship = elements(relationships, '*', 'Relationship')
    .find(item => /\/metadata\/core-properties$/u.test(item.getAttribute('Type') || ''));
  let part = (relationship?.getAttribute('Target') || '').replace(/^\.?\//u, '');
  let core = readCore(zip, part);

  if (title === '') {
    return core !== null && elements(core, DC_NS, 'title').some(item => item.textContent.trim() !== '');
  }

  if (core === null) {
    part = freePartName(zip);
    core = parseXml(`<cp:coreProperties xmlns:cp="${CORE_NS}" xmlns:dc="${DC_NS}"/>`, part);
    const root = relationships.documentElement;
    if (!relationship) {
      relationship = relationships.createElementNS(root.namespaceURI, 'Relationship');
      relationship.setAttribute('Id', 'rIdBeantragtCoreProperties');
      relationship.setAttribute('Type', CORE_RELATIONSHIP_TYPE);
      root.appendChild(relationship);
    }
    relationship.setAttribute('Target', part);
    writeXml(zip, PACKAGE_RELATIONSHIPS, relationships);

    const types = readXml(zip, CONTENT_TYPES);
    let override = elements(types, '*', 'Override').find(item => item.getAttribute('PartName') === `/${part}`);
    if (!override) {
      override = types.createElementNS(types.documentElement.namespaceURI, 'Override');
      override.setAttribute('PartName', `/${part}`);
      types.documentElement.appendChild(override);
    }
    override.setAttribute('ContentType', CORE_CONTENT_TYPE);
    writeXml(zip, CONTENT_TYPES, types);
  }

  const element = core.createElementNS(DC_NS, 'dc:title');
  element.textContent = title;
  const [previous] = elements(core, DC_NS, 'title');
  if (previous) {
    previous.parentNode.replaceChild(element, previous);
  } else {
    core.documentElement.appendChild(element);
  }
  writeXml(zip, part, core);
  return true;
}

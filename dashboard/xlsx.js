/*
 * The Senua Guard dashboard's downloads: an Excel workbook (.xlsx) and CSV, made in the browser from the tables the
 * dashboard already holds. No dependency: a workbook is a zip of a few XML files, written here uncompressed.
 *
 *   SenuaGuardXlsx.workbook( [ { name, rows: [ [ cell, ... ], ... ] }, ... ] )  -> Blob (.xlsx), the first row bold
 *   SenuaGuardXlsx.csv( rows )                                               -> Blob (.csv, UTF-8 with its mark)
 *   SenuaGuardXlsx.save( blob, filename )                                    -> the browser's download
 * A cell is a number (written as a number) or anything else (written as text).
 *
 * Copyright 2026 Senua AI Pty Ltd
 * SPDX-License-Identifier: Apache-2.0 OR GPL-2.0-or-later
 */
(function () {
  const utf8 = new TextEncoder();

  /* eslint-disable no-bitwise -- a zip's CRC-32 and its headers' DOS time and date are bit arithmetic */
  const CRC = (function () {
    const t = new Uint32Array(256);
    for (let n = 0; n < 256; n++) {
      let c = n;
      for (let k = 0; k < 8; k++) {
        c = c & 1 ? 0xedb88320 ^ (c >>> 1) : c >>> 1;
      }
      t[n] = c >>> 0;
    }
    return t;
  })();

  function crc32(bytes) {
    let c = 0xffffffff;
    for (let i = 0; i < bytes.length; i++) {
      c = CRC[(c ^ bytes[i]) & 0xff] ^ (c >>> 8);
    }
    return (c ^ 0xffffffff) >>> 0;
  }

  // A zip of the given files, each stored (method 0), names in UTF-8.
  function zip(files) {
    const now = new Date();
    const time =
      (now.getHours() << 11) |
      (now.getMinutes() << 5) |
      (now.getSeconds() >> 1);
    const date =
      ((now.getFullYear() - 1980) << 9) |
      ((now.getMonth() + 1) << 5) |
      now.getDate();
    /* eslint-enable no-bitwise */
    const parts = [];
    const central = [];
    let offset = 0;
    files.forEach(function (f) {
      const name = utf8.encode(f.name);
      const data = utf8.encode(f.data);
      const crc = crc32(data);
      const h = new DataView(new ArrayBuffer(30));
      h.setUint32(0, 0x04034b50, true);
      h.setUint16(4, 20, true);
      h.setUint16(6, 0x0800, true);
      h.setUint16(8, 0, true);
      h.setUint16(10, time, true);
      h.setUint16(12, date, true);
      h.setUint32(14, crc, true);
      h.setUint32(18, data.length, true);
      h.setUint32(22, data.length, true);
      h.setUint16(26, name.length, true);
      h.setUint16(28, 0, true);
      parts.push(new Uint8Array(h.buffer), name, data);
      const c = new DataView(new ArrayBuffer(46));
      c.setUint32(0, 0x02014b50, true);
      c.setUint16(4, 20, true);
      c.setUint16(6, 20, true);
      c.setUint16(8, 0x0800, true);
      c.setUint16(10, 0, true);
      c.setUint16(12, time, true);
      c.setUint16(14, date, true);
      c.setUint32(16, crc, true);
      c.setUint32(20, data.length, true);
      c.setUint32(24, data.length, true);
      c.setUint16(28, name.length, true);
      c.setUint32(42, offset, true);
      central.push(new Uint8Array(c.buffer), name);
      offset += 30 + name.length + data.length;
    });
    let size = 0;
    central.forEach(function (p) {
      size += p.length;
    });
    const e = new DataView(new ArrayBuffer(22));
    e.setUint32(0, 0x06054b50, true);
    e.setUint16(8, files.length, true);
    e.setUint16(10, files.length, true);
    e.setUint32(12, size, true);
    e.setUint32(16, offset, true);
    return parts.concat(central, [new Uint8Array(e.buffer)]);
  }

  // Text safe inside XML: the five special characters escaped, and the control characters XML forbids dropped.
  function xml(v) {
    return (
      String(v)
        // eslint-disable-next-line no-control-regex -- XML 1.0 forbids these control characters: they are dropped
        .replace(/[\u0000-\u0008\u000b\u000c\u000e-\u001f]/g, '')
        .replace(/&/g, '&amp;')
        .replace(/</g, '&lt;')
        .replace(/>/g, '&gt;')
        .replace(/"/g, '&quot;')
    );
  }

  function column(i) {
    let s = '';
    let n = i + 1;
    while (n > 0) {
      const m = (n - 1) % 26;
      s = String.fromCharCode(65 + m) + s;
      n = Math.floor((n - 1) / 26);
    }
    return s;
  }

  function sheet(rows) {
    const out = [
      '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>',
      '<worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">',
    ];
    if (rows.length) {
      out.push(
        '<sheetViews><sheetView workbookViewId="0"><pane ySplit="1" topLeftCell="A2" activePane="bottomLeft" state="frozen"/></sheetView></sheetViews>',
      );
    }
    out.push('<sheetData>');
    rows.forEach(function (row, r) {
      out.push(`<row r="${r + 1}">`);
      row.forEach(function (cell, c) {
        const ref = column(c) + (r + 1);
        const style = r === 0 ? ' s="1"' : '';
        if (typeof cell === 'number' && Number.isFinite(cell)) {
          out.push(`<c r="${ref}"${style}><v>${cell}</v></c>`);
        } else if (cell !== null && cell !== undefined && cell !== '') {
          out.push(
            `<c r="${ref}"${
              style
            } t="inlineStr"><is><t xml:space="preserve">${xml(
              cell,
            )}</t></is></c>`,
          );
        }
      });
      out.push('</row>');
    });
    out.push('</sheetData></worksheet>');
    return out.join('');
  }

  // A sheet's name as Excel allows it: 31 characters, none of : \ / ? * [ ].
  function sheetName(name, used) {
    const base =
      String(name || 'Sheet')
        .replace(/[:\\/?*[\]]/g, ' ')
        .slice(0, 31) || 'Sheet';
    let n = base;
    let k = 2;
    while (used[n.toLowerCase()]) {
      n = `${base.slice(0, 28)} ${k++}`;
    }
    used[n.toLowerCase()] = true;
    return n;
  }

  function workbook(sheets) {
    const used = {};
    const names = sheets.map(function (s) {
      return sheetName(s.name, used);
    });
    const files = [
      {
        name: '[Content_Types].xml',
        data: `<?xml version="1.0" encoding="UTF-8" standalone="yes"?><Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types"><Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/><Default Extension="xml" ContentType="application/xml"/><Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/><Override PartName="/xl/styles.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.styles+xml"/>${sheets
          .map(function (s, i) {
            return `<Override PartName="/xl/worksheets/sheet${
              i + 1
            }.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/>`;
          })
          .join('')}</Types>`,
      },
      {
        name: '_rels/.rels',
        data: '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"><Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="xl/workbook.xml"/></Relationships>',
      },
      {
        name: 'xl/workbook.xml',
        data: `<?xml version="1.0" encoding="UTF-8" standalone="yes"?><workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships"><sheets>${names
          .map(function (n, i) {
            return `<sheet name="${xml(n)}" sheetId="${i + 1}" r:id="rId${
              i + 1
            }"/>`;
          })
          .join('')}</sheets></workbook>`,
      },
      {
        name: 'xl/_rels/workbook.xml.rels',
        data: `<?xml version="1.0" encoding="UTF-8" standalone="yes"?><Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">${sheets
          .map(function (s, i) {
            return `<Relationship Id="rId${
              i + 1
            }" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="worksheets/sheet${
              i + 1
            }.xml"/>`;
          })
          .join(
            '',
          )}<Relationship Id="rId${sheets.length + 1}" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/styles" Target="styles.xml"/></Relationships>`,
      },
      {
        name: 'xl/styles.xml',
        data: '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><styleSheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"><fonts count="2"><font><sz val="11"/><name val="Calibri"/></font><font><b/><sz val="11"/><name val="Calibri"/></font></fonts><fills count="2"><fill><patternFill patternType="none"/></fill><fill><patternFill patternType="gray125"/></fill></fills><borders count="1"><border><left/><right/><top/><bottom/><diagonal/></border></borders><cellStyleXfs count="1"><xf numFmtId="0" fontId="0" fillId="0" borderId="0"/></cellStyleXfs><cellXfs count="2"><xf numFmtId="0" fontId="0" fillId="0" borderId="0" xfId="0"/><xf numFmtId="0" fontId="1" fillId="0" borderId="0" xfId="0" applyFont="1"/></cellXfs></styleSheet>',
      },
    ];
    sheets.forEach(function (s, i) {
      files.push({
        name: `xl/worksheets/sheet${i + 1}.xml`,
        data: sheet(s.rows || []),
      });
    });
    return new Blob(zip(files), {
      type: 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
    });
  }

  function csv(rows) {
    const text = rows
      .map(function (row) {
        return row
          .map(function (cell) {
            let s = cell === null || cell === undefined ? '' : String(cell);
            // A cell a spreadsheet would read as a formula is written as text.
            if (/^[=+\-@\t\r]/.test(s) && typeof cell !== 'number') {
              s = `'${s}`;
            }
            return /[",\r\n]/.test(s) ? `"${s.replace(/"/g, '""')}"` : s;
          })
          .join(',');
      })
      .join('\r\n');
    return new Blob([`\uFEFF${text}\r\n`], { type: 'text/csv;charset=utf-8' });
  }

  function save(blob, filename) {
    const url = URL.createObjectURL(blob);
    const a = document.createElement('a');
    a.href = url;
    a.download = filename;
    a.rel = 'noopener';
    document.body.appendChild(a);
    a.click();
    a.remove();
    setTimeout(function () {
      URL.revokeObjectURL(url);
    }, 1000);
  }

  window.SenuaGuardXlsx = { workbook, csv, save };
})();

/**
 * md5.js — 轻量 MD5（UTF-8 字符串）实现，供前端表单密码哈希使用。
 *
 * License: MIT
 * Copyright (c) 2025-2026 Xiuno BBS contributors
 *
 * 说明：
 * - MD5 算法本身由 Ronald L. Rivest 设计并属于公有领域；
 * - 本文件为独立编写的 MIT 许可实现，提供与历史版本兼容的 jQuery 插件接口 $.md5(str)；
 * - 输入按 UTF-8 编码，返回 32 位小写十六进制字符串。
 */
(function (root) {
  'use strict';

  var K = [
    0xd76aa478, 0xe8c7b756, 0x242070db, 0xc1bdceee,
    0xf57c0faf, 0x4787c62a, 0xa8304613, 0xfd469501,
    0x698098d8, 0x8b44f7af, 0xffff5bb1, 0x895cd7be,
    0x6b901122, 0xfd987193, 0xa679438e, 0x49b40821,
    0xf61e2562, 0xc040b340, 0x265e5a51, 0xe9b6c7aa,
    0xd62f105d, 0x02441453, 0xd8a1e681, 0xe7d3fbc8,
    0x21e1cde6, 0xc33707d6, 0xf4d50d87, 0x455a14ed,
    0xa9e3e905, 0xfcefa3f8, 0x676f02d9, 0x8d2a4c8a,
    0xfffa3942, 0x8771f681, 0x6d9d6122, 0xfde5380c,
    0xa4beea44, 0x4bdecfa9, 0xf6bb4b60, 0xbebfbc70,
    0x289b7ec6, 0xeaa127fa, 0xd4ef3085, 0x04881d05,
    0xd9d4d039, 0xe6db99e5, 0x1fa27cf8, 0xc4ac5665,
    0xf4292244, 0x432aff97, 0xab9423a7, 0xfc93a039,
    0x655b59c3, 0x8f0ccc92, 0xffeff47d, 0x85845dd1,
    0x6fa87e4f, 0xfe2ce6e0, 0xa3014314, 0x4e0811a1,
    0xf7537e82, 0xbd3af235, 0x2ad7d2bb, 0xeb86d391
  ];

  var S = [
    7, 12, 17, 22, 7, 12, 17, 22, 7, 12, 17, 22, 7, 12, 17, 22,
    5, 9, 14, 20, 5, 9, 14, 20, 5, 9, 14, 20, 5, 9, 14, 20,
    4, 11, 16, 23, 4, 11, 16, 23, 4, 11, 16, 23, 4, 11, 16, 23,
    6, 10, 15, 21, 6, 10, 15, 21, 6, 10, 15, 21, 6, 10, 15, 21
  ];

  function utf8Bytes(str) {
    str = String(str == null ? '' : str);
    var bytes = [];
    for (var i = 0; i < str.length; i++) {
      var code = str.charCodeAt(i);
      if (code >= 0xd800 && code <= 0xdbff && i + 1 < str.length) {
        var next = str.charCodeAt(i + 1);
        if (next >= 0xdc00 && next <= 0xdfff) {
          code = 0x10000 + ((code - 0xd800) << 10) + (next - 0xdc00);
          i++;
        }
      }
      if (code < 0x80) {
        bytes.push(code);
      } else if (code < 0x800) {
        bytes.push(0xc0 | (code >> 6), 0x80 | (code & 0x3f));
      } else if (code < 0x10000) {
        bytes.push(0xe0 | (code >> 12), 0x80 | ((code >> 6) & 0x3f), 0x80 | (code & 0x3f));
      } else {
        bytes.push(
          0xf0 | (code >> 18),
          0x80 | ((code >> 12) & 0x3f),
          0x80 | ((code >> 6) & 0x3f),
          0x80 | (code & 0x3f)
        );
      }
    }
    return bytes;
  }

  function rotl(x, c) {
    return (x << c) | (x >>> (32 - c));
  }

  function md5(input) {
    var bytes = utf8Bytes(input);
    var len = bytes.length;
    var bitLen = len * 8;
    var lo = bitLen >>> 0;
    var hi = Math.floor(bitLen / 0x100000000) >>> 0;

    bytes.push(0x80);
    while (bytes.length % 64 !== 56) bytes.push(0);
    for (var i = 0; i < 4; i++) bytes.push((lo >>> (8 * i)) & 0xff);
    for (var j = 0; j < 4; j++) bytes.push((hi >>> (8 * j)) & 0xff);

    var a0 = 0x67452301;
    var b0 = 0xefcdab89;
    var c0 = 0x98badcfe;
    var d0 = 0x10325476;

    var M = new Array(16);
    for (var off = 0; off < bytes.length; off += 64) {
      for (var w = 0; w < 16; w++) {
        var p = off + w * 4;
        M[w] = (bytes[p] | (bytes[p + 1] << 8) | (bytes[p + 2] << 16) | (bytes[p + 3] << 24)) >>> 0;
      }
      var A = a0, B = b0, C = c0, D = d0;
      for (var t = 0; t < 64; t++) {
        var F, g;
        if (t < 16) {
          F = (B & C) | (~B & D);
          g = t;
        } else if (t < 32) {
          F = (D & B) | (~D & C);
          g = (5 * t + 1) % 16;
        } else if (t < 48) {
          F = B ^ C ^ D;
          g = (3 * t + 5) % 16;
        } else {
          F = C ^ (B | ~D);
          g = (7 * t) % 16;
        }
        F = (F + A + K[t] + M[g]) >>> 0;
        A = D;
        D = C;
        C = B;
        B = (B + rotl(F, S[t])) >>> 0;
      }
      a0 = (a0 + A) >>> 0;
      b0 = (b0 + B) >>> 0;
      c0 = (c0 + C) >>> 0;
      d0 = (d0 + D) >>> 0;
    }

    var words = [a0, b0, c0, d0];
    var hex = '';
    for (var n = 0; n < 4; n++) {
      var v = words[n];
      for (var b = 0; b < 4; b++) {
        var byte = (v >>> (8 * b)) & 0xff;
        hex += (byte < 16 ? '0' : '') + byte.toString(16);
      }
    }
    return hex;
  }

  root.md5hex = md5;
  if (root.jQuery) root.jQuery.md5 = md5;
  if (root.$) root.$.md5 = md5;
  if (typeof module === 'object' && module.exports) module.exports = md5;
})(typeof window !== 'undefined' ? window : globalThis);

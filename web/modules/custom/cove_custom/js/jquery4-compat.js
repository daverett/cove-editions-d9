/**
 * @file
 * Restores the jQuery helpers removed in jQuery 4 (Drupal 11) that contrib
 * libraries still call: colorbox, jquery.cycle (views_slideshow), IMCE, token,
 * webform. jQuery object methods removed in jQuery 4 (sort, push, splice) are
 * not restored: fix the caller instead. Each helper is only defined when missing, so this does nothing on
 * jQuery 3.
 */
(function ($) {
  'use strict';

  var class2type = {};
  'Boolean Number String Function Array Date RegExp Object Error Symbol'.split(' ').forEach(function (name) {
    class2type['[object ' + name + ']'] = name.toLowerCase();
  });

  var shims = {
    isFunction: function (obj) {
      return typeof obj === 'function';
    },
    isArray: Array.isArray,
    isNumeric: function (obj) {
      var type = shims.type(obj);
      return (type === 'number' || type === 'string') && !isNaN(obj - parseFloat(obj));
    },
    trim: function (text) {
      return text == null ? '' : String(text).trim();
    },
    type: function (obj) {
      if (obj == null) {
        return String(obj);
      }
      return typeof obj === 'object' ? class2type[Object.prototype.toString.call(obj)] || 'object' : typeof obj;
    },
    parseJSON: JSON.parse,
    now: Date.now,
    isWindow: function (obj) {
      return obj != null && obj === obj.window;
    },
    nodeName: function (elem, name) {
      return !!elem && !!elem.nodeName && elem.nodeName.toLowerCase() === String(name).toLowerCase();
    },
    camelCase: function (text) {
      return String(text).replace(/^-ms-/, 'ms-').replace(/-([a-z])/g, function (all, letter) {
        return letter.toUpperCase();
      });
    }
  };

  Object.keys(shims).forEach(function (name) {
    if (typeof $[name] !== 'function') {
      $[name] = shims[name];
    }
  });
})(jQuery);

// ===== المدن والرحلات الثابتة =====
// الرحلات الثابتة تُعرض للبحث، بينما تنشئ الوكالات جداولها عبر الخادم.
// أسماء المدن وأنواع النقل والأسعار الثابتة المستخدمة في البحث والعرض.

const Data = (function () {

  // قائمة المدن مع الإحداثيات التقريبية، والحقل rail يحدد توفر القطار
  const CITIES = [
    { id: 'alger',      name: 'الجزائر العاصمة', lat: 36.7538, lng: 3.0588,  rail: true },
    { id: 'oran',       name: 'وهران',           lat: 35.6971, lng: -0.6308, rail: true },
    { id: 'constantine',name: 'قسنطينة',         lat: 36.3650, lng: 6.6147,  rail: true },
    { id: 'annaba',     name: 'عنابة',           lat: 36.9000, lng: 7.7667,  rail: true },
    { id: 'setif',      name: 'سطيف',            lat: 36.1900, lng: 5.4100,  rail: true },
    { id: 'bejaia',     name: 'بجاية',           lat: 36.7509, lng: 5.0567,  rail: true },
    { id: 'tlemcen',    name: 'تلمسان',          lat: 34.8783, lng: -1.3150, rail: true },
    { id: 'sba',        name: 'سيدي بلعباس',     lat: 35.1899, lng: -0.6309, rail: true },
    { id: 'blida',      name: 'البليدة',         lat: 36.4700, lng: 2.8300,  rail: true },
    { id: 'tizi',       name: 'تيزي وزو',        lat: 36.7118, lng: 4.0459,  rail: true },
    { id: 'biskra',     name: 'بسكرة',           lat: 34.8500, lng: 5.7333,  rail: true },
    { id: 'skikda',     name: 'سكيكدة',          lat: 36.8762, lng: 6.9067,  rail: true },
    { id: 'batna',      name: 'باتنة',           lat: 35.5559, lng: 6.1741,  rail: true },
    { id: 'chlef',      name: 'الشلف',           lat: 36.1653, lng: 1.3345,  rail: true },
    { id: 'mostaganem', name: 'مستغانم',         lat: 35.9312, lng: 0.0892,  rail: false },
    { id: 'jijel',      name: 'جيجل',            lat: 36.8200, lng: 5.7667,  rail: false },
    { id: 'bouira',     name: 'البويرة',         lat: 36.3733, lng: 3.9000,  rail: false },
    { id: 'medea',      name: 'المدية',          lat: 36.2675, lng: 2.7500,  rail: false },
    { id: 'tebessa',    name: 'تبسة',            lat: 35.4000, lng: 8.1200,  rail: false },
    { id: 'djelfa',     name: 'الجلفة',          lat: 34.6700, lng: 3.2500,  rail: false },
    { id: 'laghouat',   name: 'الأغواط',         lat: 33.8000, lng: 2.8833,  rail: false },
    { id: 'ghardaia',   name: 'غرداية',          lat: 32.4900, lng: 3.6700,  rail: false },
    { id: 'ouargla',    name: 'ورقلة',           lat: 31.9500, lng: 5.3167,  rail: false }
  ];

  // إعدادات أنواع النقل: السرعة (كم/سا) وسعر الكيلومتر (د.ج) وأوقات الانطلاق (بالدقائق من منتصف الليل)
  const TYPES = {
    train: {
      label: 'القطار', icon: 'train', speed: 90, rate: 3.2, total: 48, min: 2, max: 4,
      operators: ['القطار السريع', 'خطوط الشمال الكبرى', 'قطار الهضاب'],
      slots: [330, 480, 690, 870, 1065]
    },
    bus: {
      label: 'الحافلة', icon: 'bus', speed: 65, rate: 2.6, total: 40, min: 3, max: 6,
      operators: ['حافلات الأطلس', 'شركة النجمة للنقل', 'رحلات الهضاب', 'نقل الساحل'],
      slots: [270, 360, 450, 540, 660, 780, 930, 1080, 1260]
    },
    taxi: {
      label: 'سيارة الأجرة الجماعية', icon: 'taxi', speed: 75, rate: 3.6, total: 8, min: 3, max: 5,
      operators: ['وفاق الأجرة الجماعية', 'تاكسي الشمال', 'رفقة للنقل الجماعي'],
      slots: [300, 420, 570, 720, 840, 990]
    }
  };

  // ----- دوال مساعدة عامة -----

  // دالة تجزئة نص إلى رقم ثابت
  function hash(str) {
    let h = 1779033703 ^ str.length;
    for (let i = 0; i < str.length; i++) {
      h = Math.imul(h ^ str.charCodeAt(i), 3432918353);
      h = (h << 13) | (h >>> 19);
    }
    h = Math.imul(h ^ (h >>> 16), 2246822507);
    h = Math.imul(h ^ (h >>> 13), 3266489909);
    return (h ^ (h >>> 16)) >>> 0;
  }

  // مولّد أرقام شبه عشوائية ثابت انطلاقاً من بذرة
  function rng(seed) {
    return function () {
      seed |= 0;
      seed = (seed + 0x6D2B79F5) | 0;
      let t = Math.imul(seed ^ (seed >>> 15), 1 | seed);
      t = (t + Math.imul(t ^ (t >>> 7), 61 | t)) ^ t;
      return ((t ^ (t >>> 14)) >>> 0) / 4294967296;
    };
  }

  // خلط مصفوفة بشكل ثابت
  function shuffle(arr, rand) {
    const a = arr.slice();
    for (let i = a.length - 1; i > 0; i--) {
      const j = Math.floor(rand() * (i + 1));
      const tmp = a[i]; a[i] = a[j]; a[j] = tmp;
    }
    return a;
  }

  // المنطقة الزمنية الرسمية للجزائر (UTC+1 دون توقيت صيفي)
  const TIMEZONE = 'Africa/Algiers';

  // الوقت الحالي في الجزائر: التاريخ YYYY-MM-DD وعدد الدقائق منذ منتصف الليل
  // نعتمد Intl حتى لا يتأثر الناتج بالمنطقة الزمنية لجهاز المستخدم
  function nowAlgiers() {
    try {
      const parts = new Intl.DateTimeFormat('en-GB', {
        timeZone: TIMEZONE, hourCycle: 'h23',
        year: 'numeric', month: '2-digit', day: '2-digit', hour: '2-digit', minute: '2-digit'
      }).formatToParts(new Date());
      const g = function (t) { return parts.find(function (x) { return x.type === t; }).value; };
      return { date: g('year') + '-' + g('month') + '-' + g('day'), minutes: Number(g('hour')) * 60 + Number(g('minute')) };
    } catch (e) {
      const d = new Date();
      return { date: toDateStr(d), minutes: d.getHours() * 60 + d.getMinutes() };
    }
  }

  // تحويل تاريخ ووقت (بتوقيت الجزائر) إلى طابع زمني مطلق
  function toTimestamp(dateStr, minutes) {
    const p = function (n) { return String(n).padStart(2, '0'); };
    return new Date(dateStr + 'T' + p(Math.floor(minutes / 60)) + ':' + p(minutes % 60) + ':00+01:00').getTime();
  }

  // تحويل تاريخ إلى نص بصيغة YYYY-MM-DD حسب التوقيت المحلي
  function toDateStr(d) {
    const p = function (n) { return String(n).padStart(2, '0'); };
    return d.getFullYear() + '-' + p(d.getMonth() + 1) + '-' + p(d.getDate());
  }

  // إضافة أيام إلى نص تاريخ
  function addDays(dateStr, n) {
    const d = new Date(dateStr + 'T12:00:00');
    d.setDate(d.getDate() + n);
    return toDateStr(d);
  }

  function cityById(id) {
    return CITIES.find(function (c) { return c.id === id; }) || null;
  }

  // المسافة بالكيلومتر (خط مستقيم × معامل الطريق)
  function roadKm(a, b) {
    const R = 6371;
    const rad = Math.PI / 180;
    const dLat = (b.lat - a.lat) * rad;
    const dLng = (b.lng - a.lng) * rad;
    const x = Math.sin(dLat / 2) ** 2 +
      Math.cos(a.lat * rad) * Math.cos(b.lat * rad) * Math.sin(dLng / 2) ** 2;
    return Math.round(2 * R * Math.asin(Math.sqrt(x)) * 1.25);
  }

  // أنواع النقل المتاحة بين مدينتين
  function typesAvailable(fromId, toId) {
    const a = cityById(fromId), b = cityById(toId);
    if (!a || !b || a.id === b.id) return [];
    return ['train', 'bus', 'taxi'].filter(function (t) {
      return t !== 'train' || (a.rail && b.rail);
    });
  }

  // أقل سعر تقريبي بين مدينتين (للعرض في الوجهات الشائعة)
  function startingPrice(fromId, toId) {
    const a = cityById(fromId), b = cityById(toId);
    if (!a || !b) return 0;
    const km = roadKm(a, b);
    const prices = typesAvailable(fromId, toId).map(function (t) {
      return Math.max(150, Math.round(km * TYPES[t].rate * 0.92 / 10) * 10);
    });
    return Math.min.apply(null, prices);
  }

  // تخطيط المقاعد: مصفوفة أعمدة (أو صفوف في السيارة)، كل خانة رقم مقعد أو null (ممر) أو 'driver'
  function seatLayout(type) {
    const rows = [];
    if (type === 'taxi') {
      rows.push(['driver', 1, 2], [3, 4, 5], [6, 7, 8]);
      return rows;
    }
    const total = TYPES[type].total;
    for (let n = 1; n <= total; n += 4) {
      rows.push([n, n + 1, null, n + 2, n + 3]);
    }
    return rows;
  }

  // ----- الطبقة الحية: تأتي من api/network.php وليس من localStorage -----
  // rules: جداول الوكالات، blocks: الرحلات الملغاة، agencies: حالات الوكالات،
  // seatOccupancy: المقاعد المحجوزة. own: حجوزات المسافر الحالي فقط.
  const LIVE = { rules: 'transport-trip-rules', blocks: 'transport-trip-blocks', agencies: 'transport-agencies', seatOccupancy: 'seatOccupancy' };

  function readList(key) {
    const n=window.TransitNetwork;
    return n ? (n[Object.keys(LIVE).find(k=>LIVE[k]===key)] || []) : [];
  }

  // أسماء وأرقام الوكالات غير المعتمدة (موقوفة أو معلّقة أو مرفوضة)
  function hiddenAgencies() {
    const names = {}, ids = {};
    readList(LIVE.agencies).forEach(function (a) {
      if (a && a.status && a.status !== 'approved') { names[a.name] = true; ids[a.id] = true; }
    });
    return { names: names, ids: ids };
  }

  // رحلات العرض الثابتة. معرّفها يسمح للخادم بإعادة بنائها بدون الثقة
  // بسعر أو سعة مرسلة من المتصفح، وتطابق الوكالات المضافة في SQL.
  function builtinTrips(fromId, toId, date, km, isToday, nowMinutes) {
    const out = [];
    typesAvailable(fromId, toId).forEach(function (type) {
      const cfg = TYPES[type];
      // The numeric ID component is the slot index. Rotating operators across
      // slots keeps existing IDs stable while covering the whole timetable.
      cfg.slots.forEach(function (depart, slotIndex) {
        const operator = cfg.operators[slotIndex % cfg.operators.length];
        if (isToday && depart <= nowMinutes + 20) return;
        const id = 'builtin-' + type + '-' + fromId + '-' + toId + '-' + slotIndex + '-' + depart;
        const duration = Math.max(30, Math.round(km / cfg.speed * 60 / 5) * 5);
        const arriveRaw = depart + duration;
        const price = Math.max(150, Math.round(km * cfg.rate * 0.92 / 10) * 10);
        out.push({
          id: id, type: type, operator: operator, className: type === 'train' ? 'درجة ثانية' : 'عادية',
          from: fromId, to: toId, date: date, depart: depart, arrive: arriveRaw % 1440,
          nextDay: arriveRaw >= 1440, arriveDate: arriveRaw >= 1440 ? addDays(date, 1) : date,
          duration: duration, km: km, price: price, total: cfg.total, allocatedSeats: cfg.total,
          occupied: [], freeSeats: cfg.total, builtin: true
        });
      });
    });
    return out;
  }

  // هل يطبق جدول الوكالة على هذا التاريخ؟ لا يكفي وجود جدول للوكالة وحدها:
  // قد يكون مخصصاً لمسار أو يوم أو وقت آخر.
  function ruleRunsOnDate(rule, date) {
    if (!rule || !rule.active || !Array.isArray(rule.days)) return false;
    const day = new Date(date + 'T12:00:00Z').getUTCDay();
    if (rule.days.map(Number).indexOf(day) === -1) return false;
    return !((rule.validFrom && date < rule.validFrom) || (rule.validUntil && date > rule.validUntil));
  }

  // مفتاح الرحلة يتضمن المسار والوسيلة ووقت الانطلاق، وليس اسم المشغّل فقط.
  function ruleTripKey(trip) {
    return [trip.operator, trip.type, trip.from, trip.to, Number(trip.depart)].join('|');
  }

  // رحلات الجداول التي أنشأتها الوكالات لهذا المسار واليوم
  function ruleTrips(fromId, toId, date, km, isToday, nowMinutes) {
    const out = [];
    readList(LIVE.rules).forEach(function (rule) {
      if (!rule || rule.from !== fromId || rule.to !== toId || !TYPES[rule.type] || !ruleRunsOnDate(rule, date)) return;
      const a=cityById(fromId),b=cityById(toId);
      if(((window.TransitNetwork && window.TransitNetwork.routes) || []).some(r=>r.from===a.name&&r.to===b.name&&!r.active))return;
      if (isToday && rule.depart <= nowMinutes + 20) return;
      const cfg = TYPES[rule.type];
      const duration = Math.max(30, Math.round(km / cfg.speed * 60 / 5) * 5);
      const arriveRaw = rule.depart + duration;
      const seatCount = Math.min(cfg.total, Math.max(1, Number(rule.seats) || cfg.total));
      // المقاعد التي تتجاوز سعة الوكالة غير متاحة (تظهر محجوزة)
      const occupied = [];
      for (let n = seatCount + 1; n <= cfg.total; n++) occupied.push(n);
      out.push({
        id: 'rule-' + rule.id, type: rule.type, operator: rule.operator, className: rule.className || 'عادية',
        from: fromId, to: toId, date: date, depart: rule.depart, arrive: arriveRaw % 1440,
        nextDay: arriveRaw >= 1440, arriveDate: arriveRaw >= 1440 ? addDays(date, 1) : date,
        duration: duration, km: km, price: Number(rule.price), total: cfg.total, allocatedSeats: seatCount, occupied: occupied,
        freeSeats: Math.max(0, seatCount - occupied.filter(function (n) { return n <= seatCount; }).length), agencyId: rule.agencyId
      });
    });
    return out;
  }

  // تطبيق الطبقة الحية: إخفاء الملغاة والموقوفة ثم إضافة المقاعد المحجوزة فعلاً
  function applyLive(trips, fromId, toId, date) {
    const hidden = hiddenAgencies();
    const blocks = readList(LIVE.blocks);
    const occupancy = readList(LIVE.seatOccupancy);
    // Replace only the exact built-in departure superseded by an active
    // agency rule for this route, date, transport type and departure time.
    // A rule for another route or day must not hide these results.
    const ruled = {};
    readList(LIVE.rules).forEach(function (r) {
      if (r && r.from === fromId && r.to === toId && ruleRunsOnDate(r, date)) ruled[ruleTripKey(r)] = true;
    });
    return trips.filter(function (t) {
      if (hidden.names[t.operator] || (t.agencyId && hidden.ids[t.agencyId])) return false;
      if (t.builtin && ruled[ruleTripKey(t)]) return false;
      return !blocks.some(function (b) { return b && b.date === date && b.from === fromId && b.to === toId && b.id === t.id; });
    }).map(function (t) {
      const taken = {};
      (t.occupied || []).forEach(function (n) { taken[Number(n)] = true; });
      occupancy.forEach(function (entry) {
        if (entry && entry.id === t.id && entry.date === date && entry.from === fromId && entry.to === toId) {
          (entry.seats || []).forEach(function (n) { taken[Number(n)] = true; });
        }
      });
      t.occupied = Object.keys(taken).map(Number).filter(function (n) { return n > 0 && n <= t.total; }).sort(function (x, y) { return x - y; });
      const allocated = Number(t.allocatedSeats) || t.total;
      t.freeSeats = Math.max(0, allocated - t.occupied.filter(function (n) { return n <= allocated; }).length);
      return t;
    });
  }

  // ----- توليد الرحلات -----

  // توليد رحلات يوم معيّن بين مدينتين لكل أنواع النقل المتاحة
  function generateTrips(fromId, toId, date) {
    const a = cityById(fromId), b = cityById(toId);
    if (!a || !b || a.id === b.id || !date) return [];

    const km = roadKm(a, b);
    const now = nowAlgiers();
    const isToday = date === now.date;
    const nowMinutes = now.minutes;
    const trips = [];

    // Built-in schedules keep a fresh install searchable. Agency rules
    // replace them and are still the only source for agency-specific pricing.
    builtinTrips(fromId, toId, date, km, isToday, nowMinutes).forEach(function (t) { trips.push(t); });
    ruleTrips(fromId, toId, date, km, isToday, nowMinutes).forEach(function (t) { trips.push(t); });
    const live = applyLive(trips, fromId, toId, date);

    live.sort(function (x, y) { return x.depart - y.depart; });
    return live;
  }

  // جلب رحلة محددة بمعرّفها
  function getTrip(fromId, toId, date, id) {
    return generateTrips(fromId, toId, date).find(function (t) { return t.id === id; }) || null;
  }

  // المرافق حسب النوع والدرجة
  function amenities(trip) {
    if (trip.type === 'train') {
      const list = ['تكييف الهواء', 'مقاعد مريحة', 'مقصف في القطار', 'نقطة شحن'];
      if (trip.className === 'درجة أولى') list.push('مساحة أرجل أوسع');
      return list;
    }
    if (trip.type === 'bus') {
      const list = ['حقيبة سفر مجانية', 'مقاعد قابلة للإمالة'];
      if (trip.className === 'مكيّفة VIP') list.unshift('تكييف الهواء', 'نقطة شحن');
      return list;
    }
    return ['حقيبة صغيرة مجانية', 'انطلاق عند اكتمال المقاعد'];
  }

  // اسم نقطة الانطلاق/الوصول حسب النوع
  function stationName(type, cityName) {
    if (type === 'train') return 'محطة القطار - ' + cityName;
    if (type === 'bus') return 'المحطة البرية - ' + cityName;
    return 'موقف الأجرة الجماعية - ' + cityName;
  }

  return {
    CITIES: CITIES,
    TYPES: TYPES,
    cityById: cityById,
    toDateStr: toDateStr,
    TIMEZONE: TIMEZONE,
    nowAlgiers: nowAlgiers,
    toTimestamp: toTimestamp,
    addDays: addDays,
    roadKm: roadKm,
    typesAvailable: typesAvailable,
    startingPrice: startingPrice,
    seatLayout: seatLayout,
    generateTrips: generateTrips,
    getTrip: getTrip,
    amenities: amenities,
    stationName: stationName,
    hash: hash,
    rng: rng
  };
})();

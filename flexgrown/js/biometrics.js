/* =============================================
   FlexGrown – Biometrics Module (FR02, FR03)
   Đồng bộ 100% công thức BMI (WHO Châu Á), BMR (Mifflin/Harris/Katch), TDEE & Nước với PHP Backend
   ============================================= */

const FlexBio = (() => {
  'use strict';

  function _palMap() {
    if (typeof FlexFormulas !== 'undefined') return FlexFormulas.PAL_MAP;
    if (typeof FlexData !== 'undefined') return FlexData.PAL_MAP;
    return {
      sedentary:   { label: 'Ít vận động', factor: 1.2 },
      light:       { label: 'Vận động nhẹ', factor: 1.375 },
      moderate:    { label: 'Vận động vừa', factor: 1.55 },
      active:      { label: 'Vận động nhiều', factor: 1.725 },
      very_active: { label: 'Rất nhiều', factor: 1.9 }
    };
  }

  function _bmiCategories() {
    if (typeof FlexFormulas !== 'undefined') return FlexFormulas.BMI_CATEGORIES;
    if (typeof FlexData !== 'undefined') return FlexData.BMI_CATEGORIES;
    return [
      { max: 18.5, label: 'Thiếu cân', color: 'text-blue-500', bg: 'bg-blue-100' },
      { max: 23, label: 'Bình thường', color: 'text-emerald-600', bg: 'bg-emerald-100' },
      { max: 25, label: 'Thừa cân', color: 'text-amber-500', bg: 'bg-amber-100' },
      { max: 30, label: 'Béo phì độ I', color: 'text-orange-500', bg: 'bg-orange-100' },
      { max: 35, label: 'Béo phì độ II', color: 'text-red-500', bg: 'bg-red-100' },
      { max: Infinity, label: 'Béo phì độ III', color: 'text-red-700', bg: 'bg-red-200' }
    ];
  }

  /* ---------- TÍNH TOÁN CHỈ SỐ (FR03 – Khớp 100% với fg_calc_biometrics PHP) ---------- */
  function calculate(bio) {
    const weight = Number(bio.weight);
    const height = Number(bio.height);
    const age = parseInt(bio.age, 10);
    const gender = bio.gender;
    const pal = bio.activityLevel;
    const formula = bio.bmrFormula || 'mifflin';
    const bodyFatPct = bio.bodyFatPct;

    const heightM = height / 100;
    const bmi = Math.round((weight / (heightM * heightM)) * 10) / 10;
    const cats = _bmiCategories();
    const bmiCat = cats.find(c => bmi < c.max) || cats[cats.length - 1];

    // Match PHP exact rounding order: round(BMR) first, then round(roundedBmr * PAL)
    let bmr;
    if (typeof FlexFormulas !== 'undefined') {
      bmr = FlexFormulas.calcBmr({ formula, gender, age, weightKg: weight, heightCm: height, bodyFatPct });
    } else {
      const rawBmr = (gender === 'male' || gender === 'Nam')
        ? ((10 * weight) + (6.25 * height) - (5 * age) + 5)
        : ((10 * weight) + (6.25 * height) - (5 * age) - 161);
      bmr = Math.round(rawBmr);
    }

    const palMap = _palMap();
    const palFactor = palMap[pal] ? palMap[pal].factor : 1.55;
    const tdee = Math.round(bmr * palFactor);

    let waterBase = weight * 33;
    if (['active', 'very_active'].includes(pal)) {
      waterBase = weight * 40;
    } else if (pal === 'moderate') {
      waterBase = weight * 35;
    }
    const water = weight > 0 ? Math.round(waterBase) : 2000;

    return {
      bmi,
      bmiLabel: bmiCat.label,
      bmiCategory: bmiCat,
      bmr,
      tdee,
      palFactor,
      water
    };
  }

  function whatIf(params) {
    return calculate(params);
  }

  function validate(data) {
    const errors = [];
    if (!['male', 'female', 'Nam', 'Nữ'].includes(data.gender)) errors.push('Vui lòng chọn giới tính.');
    const ageNum = Number(String(data.age ?? '').trim());
    if (!Number.isInteger(ageNum) || ageNum < 10 || ageNum > 120) errors.push('Tuổi phải là số nguyên từ 10 đến 120.');
    const h = Number(String(data.height ?? '').trim());
    if (!Number.isFinite(h) || h < 50 || h > 250) errors.push('Chiều cao phải từ 50 đến 250 cm.');
    const w = Number(String(data.weight ?? '').trim());
    if (!Number.isFinite(w) || w < 15 || w > 350) errors.push('Cân nặng phải từ 15 đến 350 kg.');
    if (!_palMap()[data.activityLevel]) errors.push('Vui lòng chọn mức độ vận động.');
    return errors;
  }

  return {
    calculate,
    whatIf,
    validate
  };
})();

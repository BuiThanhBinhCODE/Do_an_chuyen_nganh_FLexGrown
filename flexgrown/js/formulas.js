/* =============================================
   FlexGrown – Lightweight Shared Formula Engine (~2 KB)
   Single Source of Truth đồng bộ 100% với PHP Backend (api/bootstrap.php & api/profile.php)
   Dùng nhẹ cho index.html, tracking.html, profile.html, workouts.html (không cần kéo 86 KB data.js + workout.js)
   ============================================= */

const FlexFormulas = (() => {
  'use strict';

  const PAL_MAP = {
    sedentary:   { label: 'Ít vận động (văn phòng)',         factor: 1.2 },
    light:       { label: 'Vận động nhẹ (1–3 ngày/tuần)',    factor: 1.375 },
    moderate:    { label: 'Vận động vừa (3–5 ngày/tuần)',    factor: 1.55 },
    active:      { label: 'Vận động nhiều (6–7 ngày/tuần)',  factor: 1.725 },
    very_active: { label: 'Rất nhiều (2 lần/ngày, thể lực)', factor: 1.9 }
  };

  const BMI_CATEGORIES = [
    { max: 18.5, label: 'Thiếu cân',    color: 'text-blue-500',    bg: 'bg-blue-100' },
    { max: 23,   label: 'Bình thường',  color: 'text-emerald-600', bg: 'bg-emerald-100' },
    { max: 25,   label: 'Thừa cân',     color: 'text-amber-500',   bg: 'bg-amber-100' },
    { max: 30,   label: 'Béo phì độ I', color: 'text-orange-500',  bg: 'bg-orange-100' },
    { max: 35,   label: 'Béo phì độ II',color: 'text-red-500',     bg: 'bg-red-100' },
    { max: Infinity, label: 'Béo phì độ III', color: 'text-red-700', bg: 'bg-red-200' }
  ];

  function calcBmr({ formula = 'mifflin', gender = 'male', age = 22, weightKg = 68, heightCm = 170, bodyFatPct = 18 }) {
    const isMale = (gender === 'male' || gender === 'Nam');
    if (formula === 'harris') {
      return Math.round(isMale
        ? (88.362 + 13.397 * weightKg + 4.799 * heightCm - 5.677 * age)
        : (447.593 + 9.247 * weightKg + 3.098 * heightCm - 4.330 * age));
    }
    if (formula === 'katch') {
      const bf = Math.max(3, Math.min(60, Number(bodyFatPct) || 18));
      return Math.round(370 + 21.6 * (weightKg * (1 - bf / 100)));
    }
    return Math.round(isMale
      ? ((10 * weightKg) + (6.25 * heightCm) - (5 * age) + 5)
      : ((10 * weightKg) + (6.25 * heightCm) - (5 * age) - 161));
  }

  function calcGoalCalories({ goalType = 'DuyTri', bmr = 1600, tdee = 2200, rateKgPerWeek = 0.5 }) {
    const safeRate = Math.max(0, Math.min(1, Number(rateKgPerWeek) || 0));
    const deltaDaily = Math.round((safeRate * 7700) / 7);
    let targetCalories = Math.round(tdee);
    let warning = null;
    let appliedRate = safeRate;

    if (goalType === 'GiamCan') {
      targetCalories = Math.max(1100, Math.round(tdee - Math.min(750, Math.max(200, deltaDaily))));
      if (targetCalories < bmr) {
        warning = `Mức Calo giảm cân thấp hơn BMR tối thiểu (${Math.round(bmr)} kcal). Hệ thống đã tự điều chỉnh về ngưỡng an toàn tối thiểu bằng BMR.`;
        targetCalories = Math.round(bmr);
      }
    } else if (goalType === 'TangCo') {
      targetCalories = Math.round(tdee + Math.min(550, Math.max(150, deltaDaily)));
    } else {
      targetCalories = Math.round(tdee);
      appliedRate = 0;
    }
    return { targetCalories, rateKgPerWeek: appliedRate, warning };
  }

  function calcDynamicCalories({ mets, bodyWeightKg, durationMin, sets, reps, weightKg = 0 }) {
    const m = Math.max(0.5, parseFloat(mets) || 5.0);
    const bw = (parseFloat(bodyWeightKg) > 0) ? parseFloat(bodyWeightKg) : 68;
    const dur = Math.max(1, parseFloat(durationMin) || 0);
    const s = Math.max(1, parseInt(sets, 10) || 1);
    const r = Math.max(1, parseInt(reps, 10) || 1);
    const load = Math.max(0, parseFloat(weightKg) || 0);

    const baseKcal = m * bw * (dur / 60);
    const totalReps = s * r;
    const totalVolumeKg = Math.round(s * r * load * 10) / 10;

    let intensityFactor = 1.0;
    let mode = 'weighted';
    if (load > 0) {
      const workDensityFactor = Math.min(0.55, (totalVolumeKg / Math.max(1, bw * 60)) * 0.28);
      const repSetFactor = Math.min(0.25, (totalReps / 100) * 0.14);
      const loadRatioFactor = Math.min(0.30, (load / Math.max(20, bw)) * 0.18);
      intensityFactor = Math.round(Math.max(0.85, Math.min(1.85, 0.85 + workDensityFactor + repSetFactor + loadRatioFactor)) * 1000) / 1000;
      mode = 'weighted';
    } else {
      const setFactor = Math.min(0.35, (s / 10) * 0.25);
      const repDensity = totalReps / dur;
      const repFactor = Math.min(0.45, (totalReps / 120) * 0.30 + Math.min(0.15, (repDensity / 20) * 0.15));
      intensityFactor = Math.round(Math.max(0.82, Math.min(1.65, 0.82 + setFactor + repFactor)) * 1000) / 1000;
      mode = 'bodyweight';
    }

    const caloriesBurned = Math.round(baseKcal * intensityFactor);
    return {
      baseKcal: Math.round(baseKcal * 10) / 10,
      totalReps,
      totalVolumeKg,
      intensityFactor,
      caloriesBurned,
      mode
    };
  }

  return {
    PAL_MAP,
    BMI_CATEGORIES,
    calcBmr,
    calcGoalCalories,
    calcDynamicCalories
  };
})();

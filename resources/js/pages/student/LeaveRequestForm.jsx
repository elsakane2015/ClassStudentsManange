import React, { useState, useEffect, useRef } from 'react';
import Layout from '../../components/Layout';
import axios from 'axios';
import { useLocation, useNavigate, useSearchParams } from 'react-router-dom';
import useAuthStore from '../../store/authStore';
import LeaveImageUploader from '../../components/LeaveImageUploader';

export default function LeaveRequestForm() {
    const { user } = useAuthStore();
    const navigate = useNavigate();
    const location = useLocation();
    const [searchParams] = useSearchParams();
    const editingLeave = location.state?.editMode ? location.state.leaveData : null;
    const editingDetails = (() => {
        if (!editingLeave?.details) return {};
        if (typeof editingLeave.details !== 'string') return editingLeave.details;
        try { return JSON.parse(editingLeave.details); } catch { return {}; }
    })();

    const [leaveTypes, setLeaveTypes] = useState([]);
    const [periods, setPeriods] = useState([]);
    const [eveningStatuses, setEveningStatuses] = useState([]);
    const [timeSlots, setTimeSlots] = useState([]);
    const [selectedTimeSlotId, setSelectedTimeSlotId] = useState(
        editingDetails.time_slot_id || editingLeave?.time_slot_id || null
    );
    const [showPeriodDetail, setShowPeriodDetail] = useState(false);
    const [imageSettings, setImageSettings] = useState({
        enabled: false,
        max_count: 3,
        max_size_mb: 5,
        allowed_formats: 'jpg,jpeg,png,gif,webp'
    });
    const [formData, setFormData] = useState(() => ({
        type: editingLeave?.type || '',
        start_date: editingLeave?.start_date || searchParams.get('start') || '',
        end_date: editingLeave?.end_date || searchParams.get('end') || '',
        half_day: editingLeave?.half_day || '',
        time_slot_id: editingDetails.time_slot_id || editingLeave?.time_slot_id || null,
        reason: editingLeave?.reason || '',
        details: {
            ...editingDetails,
            ...(editingLeave?.period_ids?.length ? { period_ids: editingLeave.period_ids.map(Number) } : {}),
        },
        images: editingLeave?.images || [],
        evening_study_status_id: String(
            editingLeave?.requested_evening_status?.id
            || editingLeave?.display_evening_status?.id
            || ''
        ),
        destination: editingLeave?.destination || '',
    }));
    const [error, setError] = useState(null);
    const [submitting, setSubmitting] = useState(false);
    const submittingRef = useRef(false);
    const activePeriods = periods.filter(period => period.is_active ?? true);
    const regularPeriods = activePeriods.filter(period => (period.scene || 'regular') === 'regular');
    const eveningPeriods = activePeriods.filter(period => period.scene === 'evening_study' && period.audience_scope === 'boarding');
    const eligiblePeriods = activePeriods.filter(period => (
        period.audience_scope !== 'boarding' || Boolean(user?.student?.is_boarding)
    ));
    const eligiblePeriodIds = new Set(eligiblePeriods.map(period => Number(period.id)));
    const getEffectiveSlotPeriodIds = slot => (slot?.period_ids || [])
        .map(Number)
        .filter(periodId => eligiblePeriodIds.has(periodId));
    const selectedHasEveningStudy = (formData.details?.period_ids || [])
        .some(id => eveningPeriods.some(period => Number(period.id) === Number(id)));

    // Fetch leave types and image settings on mount
    useEffect(() => {
        const fetchLeaveTypes = async () => {
            try {
                const response = await axios.get('/leave-types');
                const studentGender = user?.student?.gender;

                const studentTypes = response.data.filter(type => {
                    if (!type.is_active || !type.student_requestable) return false;

                    if (type.gender_restriction === 'all') return true;
                    if (type.gender_restriction === 'female' && studentGender === 'female') return true;
                    if (type.gender_restriction === 'male' && studentGender === 'male') return true;

                    return type.gender_restriction === 'all';
                });

                setLeaveTypes(studentTypes);
                if (studentTypes.length > 0 && !formData.type) {
                    setFormData(prev => ({ ...prev, type: studentTypes[0].slug }));
                }
            } catch (err) {
                console.error('Failed to fetch leave types:', err);
            }
        };

        const fetchImageSettings = async () => {
            try {
                const res = await axios.get('/leave-image/settings');
                setImageSettings(res.data);
            } catch (err) {
                console.error('Failed to fetch image settings:', err);
            }
        };

        fetchLeaveTypes();
        fetchImageSettings();
        if (user?.student?.is_boarding) {
            axios.get('/evening-study-statuses', { params: { student_requestable: 1 } })
                .then(response => setEveningStatuses(response.data.statuses || []))
                .catch(err => console.error('Failed to fetch evening study statuses:', err));
        }
    }, [user]);

    // Fetch periods from settings and time slots
    useEffect(() => {
        const fetchPeriodsAndTimeSlots = async () => {
            try {
                // 获取节次配置
                const settingsRes = await axios.get('/settings');
                const settingsObj = {};
                settingsRes.data.forEach(s => settingsObj[s.key] = s.value);
                if (settingsObj.attendance_periods) {
                    try {
                        const periodsData = typeof settingsObj.attendance_periods === 'string'
                            ? JSON.parse(settingsObj.attendance_periods)
                            : settingsObj.attendance_periods;
                        setPeriods(Array.isArray(periodsData) ? periodsData : []);
                    } catch (e) {
                        console.warn('Failed to parse attendance_periods', e);
                    }
                }

                // 获取时段配置
                const timeSlotsRes = await axios.get('/time-slots');
                setTimeSlots(timeSlotsRes.data || []);
            } catch (err) {
                console.error('Failed to fetch periods/time slots:', err);
            }
        };
        fetchPeriodsAndTimeSlots();
    }, []);

    // Set default option when leave type changes and has duration_select
    useEffect(() => {
        if (!formData.type || !leaveTypes.length) return;
        if (formData.details?.is_custom) return;
        if (formData.details?.period_ids?.some(id => periods.find(period => period.id === id)?.scene === 'evening_study')) return;

        const selectedType = leaveTypes.find(t => t.slug === formData.type);
        if (!selectedType) return;

        const inputType = selectedType.input_type;
        if (inputType === 'duration_select') {
            let config = selectedType.input_config;
            if (typeof config === 'string') {
                try { config = JSON.parse(config); } catch (e) { config = {}; }
            }

            const options = config?.options || [];
            if (options.length > 0) {
                const selectedOpt = formData.details.option
                    ? (options.find(opt => (typeof opt === 'object' ? opt.key : opt) === formData.details.option) || options[0])
                    : options[0];
                const optKey = typeof selectedOpt === 'object' ? selectedOpt.key : selectedOpt;
                const optLabel = typeof selectedOpt === 'object' && selectedOpt.label ? selectedOpt.label : optKey;
                const matchingSlot = timeSlots.find(slot => {
                    const slotKey = `time_slot_${slot.id}`;
                    return optKey === slotKey || optKey === String(slot.id);
                });

                if (formData.details.option && (formData.time_slot_id || !matchingSlot)) return;

                const periodIds = matchingSlot ? getEffectiveSlotPeriodIds(matchingSlot) : [];
                setFormData(prev => ({
                    ...prev,
                    time_slot_id: matchingSlot?.id || prev.time_slot_id,
                    details: {
                        ...prev.details,
                        option: optKey,
                        option_label: optLabel,
                        ...(matchingSlot ? {
                            time_slot_id: matchingSlot.id,
                            time_slot_name: matchingSlot.name,
                            period_ids: periodIds,
                            option_periods: periodIds.length
                        } : {
                            option_periods: typeof selectedOpt === 'object' && selectedOpt.periods ? selectedOpt.periods : 1
                        })
                    }
                }));
                if (matchingSlot) setSelectedTimeSlotId(matchingSlot.id);
            }
        }
    }, [formData.type, formData.details.option, formData.time_slot_id, leaveTypes, timeSlots, periods]);

    const handleChange = (e) => {
        const { name, value } = e.target;
        setFormData(prev => ({ ...prev, [name]: value }));

        if (name === 'type') {
            setFormData(prev => ({ ...prev, [name]: value, details: {}, half_day: '', time_slot_id: null, evening_study_status_id: '', destination: '' }));
            setSelectedTimeSlotId(null);
        }
    };

    const handleDetailsChange = (key, value) => {
        setFormData(prev => ({
            ...prev,
            details: { ...prev.details, [key]: value }
        }));
    };

    const handlePeriodToggle = (periodId) => {
        setFormData(prev => {
            const currentPeriods = prev.details.periods || [];
            const newPeriods = currentPeriods.includes(periodId)
                ? currentPeriods.filter(p => p !== periodId)
                : [...currentPeriods, periodId];
            return {
                ...prev,
                details: { ...prev.details, periods: newPeriods }
            };
        });
    };

    const handleImagesChange = (images) => {
        setFormData(prev => ({ ...prev, images }));
    };

    const handleSubmit = async (e) => {
        e.preventDefault();
        if (submittingRef.current) return;
        submittingRef.current = true;
        setSubmitting(true);
        setError(null);

        try {
            const selectedPeriods = formData.details?.period_ids || [];
            const submittingEveningStudy = selectedPeriods.some(id => periods.find(period => Number(period.id) === Number(id))?.scene === 'evening_study');
            const eveningDestination = (formData.destination || formData.details?.text || '').trim();
            if (submittingEveningStudy && !formData.evening_study_status_id) {
                throw new Error('请选择夜自习状态');
            }
            if (submittingEveningStudy && !eveningDestination) {
                throw new Error('请填写夜自习期间的具体去向');
            }

            // 构建提交数据
            const submitData = {
                ...formData,
                destination: submittingEveningStudy ? eveningDestination : null,
                half_day: formData.half_day || null,
                details: Object.keys(formData.details).length > 0 ? formData.details : null,
                images: formData.images.length > 0 ? formData.images : null
            };

            // 如果选择了时段，传递 time_slot_id 和 sessions (period_ids)
            if (formData.time_slot_id) {
                submitData.time_slot_id = formData.time_slot_id;
            }
            if (formData.details?.period_ids && formData.details.period_ids.length > 0) {
                submitData.sessions = formData.details.period_ids;
            }

            console.log('[LeaveRequest Submit] submitData:', submitData);
            console.log('[LeaveRequest Submit] sessions:', submitData.sessions);
            console.log('[LeaveRequest Submit] time_slot_id:', submitData.time_slot_id);
            console.log('[LeaveRequest Submit] details:', submitData.details);

            if (editingLeave) {
                await axios.put(`/leave-requests/${editingLeave.id}`, submitData);
                alert('请假申请修改成功！');
                navigate('/student/history');
            } else {
                await axios.post('/leave-requests', submitData);
                alert('请假申请提交成功！');
                navigate('/student/dashboard');
            }
        } catch (err) {
            console.error(err);
            if (err.response?.status === 409) {
                setError("检测到冲突！该日期您已有请假或考勤记录。");
            } else {
                setError(err.response?.data?.error || err.response?.data?.message || err.message || '提交失败，请重试。');
            }
        } finally {
            submittingRef.current = false;
            setSubmitting(false);
        }
    };

    const selectedLeaveType = leaveTypes.find(type => type.slug === formData.type);
    const availableEveningStatuses = eveningStatuses;
    const getInputConfig = () => {
        if (!selectedLeaveType?.input_config) return {};
        try {
            return typeof selectedLeaveType.input_config === 'string'
                ? JSON.parse(selectedLeaveType.input_config)
                : selectedLeaveType.input_config;
        } catch (e) {
            console.error('Failed to parse input_config:', e);
            return {};
        }
    };

    const inputConfig = getInputConfig();
    const inputType = selectedLeaveType?.input_type || 'none';

    const renderEveningStudyDetails = ({ showDestination = true } = {}) => (
        <div className="space-y-4 rounded-md border border-cyan-200 bg-cyan-50 p-4">
            <div>
                <label className="block text-sm font-medium text-gray-700 mb-2">夜自习状态</label>
                {availableEveningStatuses.length > 0 ? (
                    <div className="flex flex-wrap gap-2">
                        {availableEveningStatuses.map(status => (
                            <button
                                key={status.id}
                                type="button"
                                onClick={() => setFormData(prev => ({ ...prev, evening_study_status_id: String(status.id) }))}
                                className={`rounded-md border px-3 py-2 text-sm transition-colors ${String(formData.evening_study_status_id) === String(status.id)
                                    ? 'border-cyan-700 bg-cyan-700 text-white'
                                    : 'border-gray-300 bg-white text-gray-700 hover:bg-gray-50'
                                    }`}
                            >
                                {status.name}
                            </button>
                        ))}
                    </div>
                ) : (
                    <p className="text-sm text-red-600">尚未配置学生可申请的夜自习状态，请联系管理员</p>
                )}
            </div>
            {showDestination && (
                <label className="block text-sm font-medium text-gray-700">
                    具体去向
                    <input
                        required
                        value={formData.destination}
                        onChange={event => setFormData(prev => ({ ...prev, destination: event.target.value }))}
                        className="mt-1 block w-full rounded-md border border-gray-300 bg-white p-2 text-sm"
                        placeholder="宿舍、家中或活动地点"
                    />
                </label>
            )}
        </div>
    );

    const renderTypeSpecificInputs = () => {
        if (!selectedLeaveType || inputType === 'none') return null;

        switch (inputType) {
            case 'time':
                return (
                    <div className="space-y-4">
                        <div>
                            <label className="block text-sm font-medium text-gray-700">时间</label>
                            <input
                                type="time"
                                value={formData.details.time || ''}
                                onChange={(e) => handleDetailsChange('time', e.target.value)}
                                className="mt-1 block w-full rounded-md border-gray-300 shadow-sm focus:border-indigo-500 focus:ring-indigo-500 sm:text-sm border p-2"
                            />
                        </div>
                        {inputConfig.require_period && (
                            <div>
                                <label className="block text-sm font-medium text-gray-700">选择节次</label>
                                <select
                                    value={formData.details.period || ''}
                                    onChange={(e) => handleDetailsChange('period', parseInt(e.target.value))}
                                    className="mt-1 block w-full rounded-md border-gray-300 shadow-sm focus:border-indigo-500 focus:ring-indigo-500 sm:text-sm border p-2"
                                >
                                    <option value="">请选择节次</option>
                                    {regularPeriods.map((p) => (
                                        <option key={p.id} value={p.id}>{p.name}</option>
                                    ))}
                                </select>
                            </div>
                        )}
                    </div>
                );

            case 'period_select':
                if (inputConfig.options && inputConfig.options.length > 0) {
                    return (
                        <div>
                            <label className="block text-sm font-medium text-gray-700 mb-2">选择选项</label>
                            <div className="space-y-2">
                                {inputConfig.options.map(opt => {
                                    const optKey = typeof opt === 'object' ? opt.key : opt;
                                    const optLabel = typeof opt === 'object' && opt.label ? opt.label : optKey;
                                    return (
                                        <label key={optKey} className="flex items-center">
                                            <input
                                                type="radio"
                                                name="period_option"
                                                className="h-4 w-4 text-indigo-600 border-gray-300 focus:ring-indigo-500"
                                                checked={formData.details.option === optKey}
                                                onChange={() => handleDetailsChange('option', optKey)}
                                            />
                                            <span className="ml-2 text-sm text-gray-700">{optLabel}</span>
                                        </label>
                                    );
                                })}
                            </div>
                        </div>
                    );
                }

                return (
                    <div>
                        <label className="block text-sm font-medium text-gray-700 mb-2">选择节次</label>
                        <div className="grid grid-cols-4 gap-2">
                            {regularPeriods.map((p) => (
                                <label
                                    key={p.id}
                                    className={`flex items-center justify-center p-2 border rounded cursor-pointer ${formData.details.periods?.includes(p.id)
                                        ? 'bg-indigo-100 border-indigo-500 text-indigo-700'
                                        : 'hover:bg-gray-50'
                                        }`}
                                >
                                    <input
                                        type="checkbox"
                                        className="sr-only"
                                        checked={formData.details.periods?.includes(p.id) || false}
                                        onChange={() => handlePeriodToggle(p.id)}
                                    />
                                    {p.name}
                                </label>
                            ))}
                        </div>
                    </div>
                );

            case 'duration_select':
                // 使用时段配置而非请假类型的options
                if (timeSlots.length === 0) {
                    return (
                        <div className="p-3 bg-yellow-50 rounded text-sm text-yellow-700">
                            暂无时段配置，请联系管理员在系统设置中配置时段
                        </div>
                    );
                }

                // 多天请假也可以选择时段，所有天都使用相同的时段

                // 时段只是节次预设；夜自习通过节次的适用范围动态加入或过滤。
                // inputConfig.options 格式: [{key: "time_slot_1", label: "早操"}, ...]
                const canRequestEveningStudy = Boolean(
                    user?.student?.is_boarding
                    && eveningPeriods.length > 0
                );
                if ((!inputConfig.options || inputConfig.options.length === 0) && !canRequestEveningStudy) {
                    return (
                        <div className="p-3 bg-yellow-50 rounded text-sm text-yellow-700">
                            该请假类型未配置可选时段，请联系管理员
                        </div>
                    );
                }

                const allowedSlotKeys = (inputConfig.options || []).map(opt =>
                    typeof opt === 'object' ? opt.key : opt
                );
                // 支持两种格式的 key: "time_slot_1" 或直接时段 ID
                const filteredTimeSlots = timeSlots.filter(slot => {
                    const slotKey = `time_slot_${slot.id}`;
                    const effectivePeriodIds = getEffectiveSlotPeriodIds(slot);
                    const hasRegularPeriod = effectivePeriodIds.some(id => regularPeriods.some(period => Number(period.id) === id));
                    const isEveningOnly = effectivePeriodIds.length > 0
                        && effectivePeriodIds.every(id => eveningPeriods.some(period => Number(period.id) === id));
                    return slot.is_active !== false
                        && effectivePeriodIds.length > 0
                        && (isEveningOnly
                            || (hasRegularPeriod
                                && (allowedSlotKeys.includes(slotKey) || allowedSlotKeys.includes(String(slot.id)))));
                });

                if (filteredTimeSlots.length === 0) {
                    return (
                        <div className="p-3 bg-yellow-50 rounded text-sm text-yellow-700">
                            该请假类型配置的时段不存在于系统时段中，请联系管理员检查配置
                        </div>
                    );
                }

                const handleTimeSlotSelect = (slot) => {
                    const effectivePeriodIds = getEffectiveSlotPeriodIds(slot);
                    const includesEveningStudy = effectivePeriodIds.some(id => eveningPeriods.some(period => Number(period.id) === id));
                    setSelectedTimeSlotId(slot.id);
                    setShowPeriodDetail(false);
                    setFormData(prev => ({
                        ...prev,
                        time_slot_id: slot.id,
                        evening_study_status_id: includesEveningStudy ? prev.evening_study_status_id : '',
                        destination: includesEveningStudy ? prev.destination : '',
                        details: {
                            time_slot_id: slot.id,
                            time_slot_name: slot.name,
                            period_ids: effectivePeriodIds,
                            period_names: effectivePeriodIds.map(id => periods.find(period => Number(period.id) === id)?.name).filter(Boolean),
                            display_label: slot.name,
                            option: `time_slot_${slot.id}`,
                            option_label: slot.name,
                            option_periods: effectivePeriodIds.length,
                            is_custom: false,
                        }
                    }));
                };

                const selectedSlot = timeSlots.find(s => s.id === selectedTimeSlotId);

                return (
                    <div className="space-y-3">
                        <label className="block text-sm font-medium text-gray-700">选择时段</label>
                        <div className="flex flex-wrap gap-2">
                            {filteredTimeSlots.map(slot => {
                                const effectivePeriodCount = getEffectiveSlotPeriodIds(slot).length;
                                return (
                                <button
                                    key={slot.id}
                                    type="button"
                                    onClick={() => handleTimeSlotSelect(slot)}
                                    className={`px-4 py-2 rounded-lg border text-sm transition-colors ${selectedTimeSlotId === slot.id
                                        ? 'bg-indigo-600 text-white border-indigo-600'
                                        : 'bg-white border-gray-300 hover:bg-gray-50'
                                        }`}
                                >
                                    {slot.name}
                                    <span className={`text-xs ml-1 ${selectedTimeSlotId === slot.id ? 'text-indigo-200' : 'text-gray-400'}`}>
                                        ({effectivePeriodCount}节)
                                    </span>
                                </button>
                                );
                            })}
                        </div>

                        {(selectedSlot || showPeriodDetail || filteredTimeSlots.length > 0) && (
                            <div className="mt-2">
                                <button
                                    type="button"
                                    onClick={() => setShowPeriodDetail(!showPeriodDetail)}
                                    className="text-xs text-indigo-600 hover:text-indigo-800"
                                >
                                    {showPeriodDetail ? '▲ 收起自定义节次' : '▼ 自定义节次（可选）'}
                                </button>
                                {showPeriodDetail && (
                                    <div className="mt-2 p-3 bg-gray-50 rounded border border-gray-200">
                                        <div className="text-xs text-gray-500 mb-2">
                                            点击可单独选择/取消节次：
                                        </div>
                                        <div className="flex flex-wrap gap-2">
                                            {eligiblePeriods.map(period => {
                                                const isSelected = formData.details.period_ids?.includes(period.id);
                                                const isInSlot = selectedSlot
                                                    ? getEffectiveSlotPeriodIds(selectedSlot).includes(Number(period.id))
                                                    : false;
                                                return (
                                                    <label
                                                        key={period.id}
                                                        className={`px-3 py-1.5 rounded border text-sm cursor-pointer transition-colors ${isSelected
                                                            ? 'bg-indigo-100 border-indigo-500 text-indigo-700'
                                                            : isInSlot
                                                                ? 'bg-gray-100 border-gray-300 text-gray-500 hover:bg-gray-200'
                                                                : 'bg-white border-gray-200 text-gray-400 hover:bg-gray-50'
                                                            }`}
                                                    >
                                                        <input
                                                            type="checkbox"
                                                            className="sr-only"
                                                            checked={isSelected}
                                                            onChange={() => {
                                                                const currentIds = formData.details.period_ids || [];
                                                                const rawNewIds = isSelected
                                                                    ? currentIds.filter(id => id !== period.id)
                                                                    : [...currentIds, period.id];
                                                                const newIds = Array.from(new Set(rawNewIds.map(Number))).sort((a, b) => a - b);
                                                                const matchedSlot = filteredTimeSlots.find(slot => {
                                                                    const slotIds = Array.from(new Set(getEffectiveSlotPeriodIds(slot).map(Number))).sort((a, b) => a - b);
                                                                    return slotIds.length === newIds.length && slotIds.every((v, idx) => v === newIds[idx]);
                                                                });
                                                                const newPeriodNames = eligiblePeriods
                                                                    .filter(item => newIds.includes(Number(item.id)))
                                                                    .map(item => item.name);
                                                                setSelectedTimeSlotId(matchedSlot ? matchedSlot.id : null);
                                                                setFormData(prev => {
                                                                    const nextDetails = { ...prev.details };
                                                                    nextDetails.period_ids = newIds;
                                                                    nextDetails.period_names = newPeriodNames;
                                                                    nextDetails.option_periods = newIds.length;
                                                                    if (matchedSlot) {
                                                                        nextDetails.time_slot_id = matchedSlot.id;
                                                                        nextDetails.time_slot_name = matchedSlot.name;
                                                                        nextDetails.option = `time_slot_${matchedSlot.id}`;
                                                                        nextDetails.option_label = matchedSlot.name;
                                                                        nextDetails.display_label = matchedSlot.name;
                                                                        nextDetails.is_custom = false;
                                                                    } else {
                                                                        delete nextDetails.time_slot_id;
                                                                        delete nextDetails.time_slot_name;
                                                                        delete nextDetails.option_label;
                                                                        delete nextDetails.display_label;
                                                                        if (typeof nextDetails.option === 'string' && /^time_slot_\d+$/.test(nextDetails.option)) {
                                                                            delete nextDetails.option;
                                                                        }
                                                                        nextDetails.is_custom = true;
                                                                    }
                                                                    return {
                                                                        ...prev,
                                                                        time_slot_id: matchedSlot ? matchedSlot.id : null,
                                                                        details: nextDetails
                                                                    };
                                                                });
                                                            }}
                                                        />
                                                        {period.name}
                                                    </label>
                                                );
                                            })}
                                        </div>
                                        <div className="mt-2 text-xs text-gray-500">
                                            已选：{(formData.details.period_ids || []).length}节
                                        </div>
                                    </div>
                                )}
                            </div>
                        )}

                        {selectedHasEveningStudy && renderEveningStudyDetails()}
                    </div>
                );

            case 'text':
                // 文本输入类型（如"特殊"的"去向说明"）
                const textLabel = inputConfig.label || '说明';
                const textPlaceholder = inputConfig.placeholder || `请输入${textLabel}...`;
                const withPeriods = inputConfig.with_periods ?? false;

                return (
                    <div className="space-y-4">
                        <div>
                            <label className="block text-sm font-medium text-gray-700">{textLabel}</label>
                            <input
                                type="text"
                                value={formData.details.text || ''}
                                onChange={(e) => handleDetailsChange('text', e.target.value)}
                                placeholder={textPlaceholder}
                                className="mt-1 block w-full rounded-md border-gray-300 shadow-sm focus:border-indigo-500 focus:ring-indigo-500 sm:text-sm border p-2"
                            />
                        </div>
                        {withPeriods && eligiblePeriods.length > 0 && (
                            <div>
                                <label className="block text-sm font-medium text-gray-700 mb-2">选择节次</label>
                                <div className="flex flex-wrap gap-2">
                                            {eligiblePeriods.map(period => {
                                        const isSelected = formData.details.period_ids?.includes(period.id);
                                        return (
                                            <label
                                                key={period.id}
                                                className={`px-3 py-1.5 rounded border text-sm cursor-pointer transition-colors ${isSelected
                                                    ? 'bg-indigo-100 border-indigo-500 text-indigo-700'
                                                    : 'bg-white border-gray-200 text-gray-600 hover:bg-gray-50'
                                                    }`}
                                            >
                                                <input
                                                    type="checkbox"
                                                    className="sr-only"
                                                    checked={isSelected}
                                                    onChange={() => {
                                                        const currentIds = formData.details.period_ids || [];
                                                        let newIds;
                                                        if (isSelected) {
                                                            newIds = currentIds.filter(id => id !== period.id);
                                                        } else {
                                                            newIds = [...currentIds, period.id];
                                                        }
                                                        // 同时保存节次ID和名称
                                                        const newNames = newIds.map(id =>
                                                            eligiblePeriods.find(p => p.id === id)?.name
                                                        ).filter(Boolean);
                                                        setFormData(prev => ({
                                                            ...prev,
                                                            details: {
                                                                ...prev.details,
                                                                period_ids: newIds,
                                                                period_names: newNames,
                                                                option_periods: newIds.length
                                                            }
                                                        }));
                                                    }}
                                                />
                                                {period.name}
                                            </label>
                                        );
                                    })}
                                </div>
                                <div className="mt-2 text-xs text-gray-500">
                                    已选：{(formData.details.period_ids || []).length}节
                                </div>
                            </div>
                        )}
                        {withPeriods && selectedHasEveningStudy && renderEveningStudyDetails({ showDestination: false })}
                    </div>
                );

            default:
                return null;
        }
    };

    return (
        <Layout>
            <div className="max-w-2xl mx-auto bg-white p-8 rounded-lg shadow-md">
                <h2 className="text-2xl font-bold mb-6">{editingLeave ? '编辑请假申请' : '新建请假申请'}</h2>

                {error && (
                    <div className="mb-4 bg-red-50 text-red-700 p-4 rounded">
                        {error}
                    </div>
                )}

                <form onSubmit={handleSubmit} className="space-y-6">
                    <div className="grid grid-cols-1 gap-6 sm:grid-cols-2">
                        <div>
                            <label className="block text-sm font-medium text-gray-700">请假类型</label>
                            <select
                                name="type"
                                value={formData.type}
                                onChange={handleChange}
                                required
                                className="mt-1 block w-full rounded-md border-gray-300 shadow-sm focus:border-indigo-500 focus:ring-indigo-500 sm:text-sm border p-2"
                            >
                                <option value="">-- 请选择 --</option>
                                {leaveTypes.map(type => (
                                    <option key={type.id} value={type.slug}>
                                        {type.name}
                                    </option>
                                ))}
                            </select>
                        </div>
                    </div>

                    <div className="grid grid-cols-1 gap-6 sm:grid-cols-2">
                        <div>
                            <label className="block text-sm font-medium text-gray-700">开始日期</label>
                            <input
                                type="date"
                                name="start_date"
                                required
                                value={formData.start_date}
                                onChange={handleChange}
                                className="mt-1 block w-full rounded-md border-gray-300 shadow-sm focus:border-indigo-500 focus:ring-indigo-500 sm:text-sm border p-2"
                            />
                        </div>
                        <div>
                            <label className="block text-sm font-medium text-gray-700">结束日期</label>
                            <input
                                type="date"
                                name="end_date"
                                required
                                value={formData.end_date}
                                onChange={handleChange}
                                className="mt-1 block w-full rounded-md border-gray-300 shadow-sm focus:border-indigo-500 focus:ring-indigo-500 sm:text-sm border p-2"
                            />
                        </div>
                    </div>

                    {renderTypeSpecificInputs()}

                    {/* 申请理由 - 文本输入类型不显示（去向说明已替代） */}
                    {inputType !== 'text' && (
                        <div>
                            <label className="block text-sm font-medium text-gray-700">申请理由</label>
                            <textarea
                                name="reason"
                                rows="4"
                                required
                                value={formData.reason}
                                onChange={handleChange}
                                className="mt-1 block w-full rounded-md border-gray-300 shadow-sm focus:border-indigo-500 focus:ring-indigo-500 sm:text-sm border p-2"
                                placeholder="请说明请假原因..."
                            ></textarea>
                        </div>
                    )}

                    {/* Image Upload */}
                    {imageSettings.enabled && (
                        <LeaveImageUploader
                            images={formData.images}
                            onChange={handleImagesChange}
                            maxCount={imageSettings.max_count}
                            maxSizeMb={imageSettings.max_size_mb}
                            allowedFormats={imageSettings.allowed_formats}
                        />
                    )}

                    <div className="flex justify-end">
                        <button
                            type="button"
                            onClick={() => navigate(editingLeave ? '/student/history' : '/student/dashboard')}
                            className="mr-3 bg-white py-2 px-4 border border-gray-300 rounded-md shadow-sm text-sm font-medium text-gray-700 hover:bg-gray-50 focus:outline-none"
                        >
                            取消
                        </button>
                        <button
                            type="submit"
                            disabled={submitting}
                            className="inline-flex justify-center py-2 px-4 border border-transparent shadow-sm text-sm font-medium rounded-md text-white bg-indigo-600 hover:bg-indigo-700 focus:outline-none focus:ring-2 focus:ring-offset-2 focus:ring-indigo-500 disabled:opacity-50"
                        >
                            {submitting ? '保存中...' : (editingLeave ? '保存修改' : '提交申请')}
                        </button>
                    </div>
                </form>
            </div>
        </Layout>
    );
}

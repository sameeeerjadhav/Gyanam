import { describe, it, expect } from 'vitest';
import { parseExamConfig, formatExamConfig } from '../../gyanamexam/src/utils/examConfigParser.js';

const validConfig = () => ({
  examId: 'exam-ccpp-main',
  examType: 'main',
  duration: 60,
  questionCount: 40,
  title: 'CCPP MAIN',
  passingScore: 40,
  security: {
    fullScreenRequired: true,
    cameraRequired: true,
    microphoneRequired: false,
    tabSwitchLimit: 3,
    allowReview: true,
    allowSkip: true,
  },
});

describe('examConfigParser', () => {
  it('parses a valid main exam config and round-trips via formatExamConfig', () => {
    const parsed = parseExamConfig(validConfig());
    expect(parsed.examId).toBe('exam-ccpp-main');
    expect(parsed.examType).toBe('main');
    expect(parsed.duration).toBe(60);
    expect(parsed.questionCount).toBe(40);
    expect(formatExamConfig(parsed)).toEqual(parsed);
  });

  it('accepts demo examType and boundary passing scores 0 and 100', () => {
    expect(parseExamConfig({ ...validConfig(), examType: 'demo', passingScore: 0 }).passingScore).toBe(0);
    expect(parseExamConfig({ ...validConfig(), passingScore: 100 }).passingScore).toBe(100);
  });

  it('rejects null, non-object, invalid examType, non-positive duration/questionCount', () => {
    expect(() => parseExamConfig(null)).toThrow(/object/);
    expect(() => parseExamConfig({ ...validConfig(), examType: 'practice' })).toThrow(/examType/);
    expect(() => parseExamConfig({ ...validConfig(), duration: 0 })).toThrow(/duration/);
    expect(() => parseExamConfig({ ...validConfig(), questionCount: -1 })).toThrow(/questionCount/);
  });

  it('rejects out-of-range passingScore and non-boolean security flags', () => {
    expect(() => parseExamConfig({ ...validConfig(), passingScore: -1 })).toThrow(/passingScore/);
    expect(() => parseExamConfig({ ...validConfig(), passingScore: 101 })).toThrow(/passingScore/);
    expect(() => parseExamConfig({
      ...validConfig(),
      security: { fullScreenRequired: 'yes', cameraRequired: false, microphoneRequired: false },
    })).toThrow(/fullScreenRequired/);
  });

  it('rejects missing required fields in formatExamConfig', () => {
    expect(() => formatExamConfig(null)).toThrow(/object/);
    expect(() => formatExamConfig({ examType: 'main' })).toThrow(/examId/);
  });
});

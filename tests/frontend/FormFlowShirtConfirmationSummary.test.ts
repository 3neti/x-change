import { describe, expect, it } from 'vitest'
import { useFormFlowSummary } from '@/composables/useFormFlowSummary'

describe('shirt claim confirmation summary', () => {
    const { flattenCollectedData, groupDataBySection } = useFormFlowSummary()

    it('shows the submitted name and shirt answers before saving', () => {
        const sections = groupDataBySection(flattenCollectedData([
            { mobile: '+639170000000' },
            { full_name: 'Sample claimant', color: 'White', size: 'L', remarks: 'Please fold' },
        ]))

        expect(sections.find(section => section.title === 'Personal Information')?.fields)
            .toContainEqual({ key: 'full_name', label: 'Full Name', value: 'Sample claimant' })
        expect(sections.find(section => section.title === 'Shirt Details')?.fields).toEqual([
            { key: 'color', label: 'Color', value: 'White' },
            { key: 'size', label: 'Size', value: 'L' },
            { key: 'remarks', label: 'Remarks', value: 'Please fold' },
        ])
    })

    it('omits blank remarks and preserves the name-only review', () => {
        const shirt = groupDataBySection({ full_name: 'Sample claimant', color: 'Blue', size: 'XL', remarks: ' ' })
            .find(section => section.title === 'Shirt Details')
        expect(shirt?.fields.map(field => field.key)).toEqual(['color', 'size'])
        expect(groupDataBySection({ full_name: 'Sample claimant' }).map(section => section.title))
            .toEqual(['Personal Information'])
    })
})
